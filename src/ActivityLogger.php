<?php

namespace BradTipper\ActivityLog;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\NullHTTPRequest;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Writes activity log entries. Use this for your own events:
 *
 *     ActivityLogger::singleton()->log('shop.refunded', ['object' => $order, 'data' => ['amount' => 10]]);
 */
class ActivityLogger
{
    use Configurable;
    use Extensible;
    use Injectable;

    private static bool $enabled = true;

    private int $suspended = 0;

    private bool $writing = false;

    /**
     * Record an event.
     *
     * Context keys, all optional:
     *  - object:   DataObject the event is about
     *  - related:  second DataObject involved; the event shows in its history too
     *  - data:     array of custom data
     *  - changes:  ['Field' => ['old' => x, 'new' => y]]
     *  - message:  replaces the configured message template
     *  - fields:   field names for {fields}, if not the keys of `changes`
     *  - actor:    Member who did it, or null for nobody (defaults to the current user)
     *  - category, severity, type (label for the object), title (name for the object)
     *
     * Returns null if the event was not logged.
     */
    public function log(string $event, array $context = []): ?ActivityLogEntry
    {
        // `writing` stops providers and hooks that write records from logging recursively
        if ($this->suspended > 0 || $this->writing || !static::config()->get('enabled')) {
            return null;
        }

        $this->writing = true;
        try {
            return $this->write($event, $context);
        } catch (Throwable $e) {
            if (static::config()->get('throw_errors')) {
                throw $e;
            }
            Injector::inst()->get(LoggerInterface::class)->error(
                "Activity log: could not record '{$event}': {$e->getMessage()}",
                ['exception' => $e]
            );
            return null;
        } finally {
            $this->writing = false;
        }
    }

    /**
     * Run a callback without logging anything, e.g. during a bulk import.
     */
    public function withoutLogging(callable $callback): mixed
    {
        $this->suspend();
        try {
            return $callback();
        } finally {
            $this->resume();
        }
    }

    public function suspend(): void
    {
        $this->suspended++;
    }

    public function resume(): void
    {
        $this->suspended = max(0, $this->suspended - 1);
    }

    /**
     * Delete entries older than the given number of days. Returns how many were deleted.
     */
    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $cutoff = date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $days * 86400);
        // A single query, so pruning stays quick on large tables
        $table = DataObject::getSchema()->tableName(ActivityLogEntry::class);
        SQLDelete::create("\"{$table}\"", ['"Created" < ?' => $cutoff])->execute();

        return DB::affected_rows();
    }

    private function write(string $event, array $context): ?ActivityLogEntry
    {
        $definition = (static::config()->get('events') ?? [])[$event] ?? [];
        if ($definition === false || ($definition['enabled'] ?? true) === false) {
            return null;
        }
        if ($this->matches($event, static::config()->get('exclude_events') ?? [])) {
            return null;
        }
        $isCli = Director::is_cli();
        if ($isCli && !static::config()->get('log_cli')) {
            return null;
        }

        $actor = array_key_exists('actor', $context) ? $context['actor'] : $this->currentUser();
        if ($actor && $this->isExcludedMember($actor)) {
            return null;
        }

        $request = $this->currentRequest();
        $ip = $request ? (string) $request->getIP() : '';
        $excludedIPs = array_values(static::config()->get('exclude_ips') ?? []);
        if ($ip !== '' && $excludedIPs && IpUtils::checkIp($ip, $excludedIPs)) {
            return null;
        }

        $object = $context['object'] ?? null;
        if ($object !== null && !$object instanceof DataObject) {
            throw new InvalidArgumentException("'object' must be a DataObject");
        }

        $related = $context['related'] ?? null;
        if ($related !== null && !$related instanceof DataObject) {
            throw new InvalidArgumentException("'related' must be a DataObject");
        }

        $entry = ActivityLogEntry::create();
        $entry->Event = $event;
        if ($related) {
            $entry->RelatedBaseClass = $related->baseClass();
            $entry->RelatedID = (int) ($related->ID ?: $related->OldID);
        }
        $entry->Category = $context['category'] ?? $definition['category'] ?? strstr($event . '.', '.', true);
        $entry->Severity = $context['severity'] ?? $definition['severity'] ?? 'info';

        if ($object) {
            $entry->ObjectClass = get_class($object);
            $entry->ObjectBaseClass = $object->baseClass();
            $entry->ObjectID = (int) ($object->ID ?: $object->OldID);
            $entry->ObjectTitle = $this->clip($context['title'] ?? $this->titleOf($object), 255);
        }

        if ($actor) {
            $entry->MemberID = (int) $actor->ID;
            $entry->ActorName = $this->clip(trim((string) $actor->getName()) ?: (string) $actor->Email, 255);
            $entry->ActorEmail = $this->clip((string) $actor->Email, 255);
        } else {
            $entry->ActorName = $isCli ? 'System' : 'Anonymous';
        }

        $entry->Source = $isCli ? 'cli' : 'web';
        if ($request && !$isCli) {
            // Path only: query strings can carry password reset and login tokens
            $path = (string) $request->getURL();
            $entry->URL = $this->clip('/' . ltrim($path, '/'), 2048);
            $entry->Method = $request->httpMethod();
            if (preg_match('#^admin(/|$)#', ltrim($path, '/'))) {
                $entry->Source = 'cms';
            }
        }
        if (static::config()->get('record_ip') && $ip !== '') {
            $entry->IP = static::config()->get('anonymise_ip') ? $this->anonymise($ip) : $ip;
        }
        if ($request && static::config()->get('record_user_agent')) {
            $entry->UserAgent = $this->clip((string) $request->getHeader('User-Agent'), 500);
        }

        $changes = $this->sanitiseChanges($context['changes'] ?? []);
        $entry->setJSON('Changes', $changes);

        $data = $context['data'] ?? [];
        foreach (static::config()->get('context_providers') ?? [] as $providerClass) {
            if (!$providerClass) {
                continue;
            }
            $provider = Injector::inst()->get($providerClass);
            if (!$provider instanceof ActivityContextProvider) {
                throw new InvalidArgumentException("{$providerClass} must implement ActivityContextProvider");
            }
            $data = array_merge($data, $provider->getActivityContext($event, $object, $data));
        }
        $data = $this->sanitise($data);
        $entry->setJSON('ExtraData', $data);

        $entry->Message = $context['message'] ?? $this->renderMessage(
            $definition['message'] ?? '{actor}: ' . $event,
            [
                'actor' => $entry->ActorName,
                'type' => $context['type'] ?? ($object ? $object->i18n_singular_name() : 'record'),
                'object' => (string) $entry->ObjectTitle,
                'fields' => implode(', ', $context['fields'] ?? array_keys($changes)),
            ],
            $data
        );

        // Any extension returning false stops the entry being saved
        $results = $this->extend('onBeforeActivityLog', $entry, $context);
        if (in_array(false, $results, true)) {
            return null;
        }

        $entry->write();
        $this->extend('onAfterActivityLog', $entry, $context);

        return $entry;
    }

    /**
     * Who is acting: the signed-in member, or on the command line the member a queued job runs as.
     */
    public function currentUser(): ?Member
    {
        $user = Security::getCurrentUser();
        // With no controller, queuedjobs only records its "run as" member in the session
        if (!$user && Director::is_cli() && !empty($_SESSION['loggedInAs'])) {
            $user = Member::get()->byID((int) $_SESSION['loggedInAs']);
        }
        return $user;
    }

    public function titleOf(DataObject $object, ?string $titleField = null): string
    {
        $title = $titleField ? (string) $object->{$titleField} : '';
        if (trim($title) === '') {
            $title = (string) $object->getTitle();
        }
        return trim($title) === '' ? '#' . ($object->ID ?: $object->OldID) : $title;
    }

    /**
     * Whether a field or data key holds something that must never be stored.
     */
    public function isRedacted(string $name, array $extraPatterns = []): bool
    {
        return $this->matches($name, array_merge(static::config()->get('redact_fields') ?? [], $extraPatterns));
    }

    /**
     * Redact and truncate values, recursively.
     */
    public function sanitise(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $clean[$key] = is_string($key) && $this->isRedacted($key) ? '[redacted]' : $this->sanitiseValue($value);
        }
        return $clean;
    }

    private function sanitiseChanges(array $changes): array
    {
        $clean = [];
        foreach ($changes as $field => $change) {
            $redact = $this->isRedacted((string) $field);
            $clean[$field] = [
                'old' => $redact ? '[redacted]' : $this->sanitiseValue($change['old'] ?? null),
                'new' => $redact ? '[redacted]' : $this->sanitiseValue($change['new'] ?? null),
            ];
        }
        return $clean;
    }

    private function sanitiseValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->sanitise($value);
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return '[' . get_debug_type($value) . ']';
        }
        $value = mb_scrub((string) $value, 'UTF-8');
        $max = (int) static::config()->get('max_value_length');
        return $max > 0 && mb_strlen($value) > $max ? mb_substr($value, 0, $max) . '…' : $value;
    }

    private function renderMessage(string $template, array $values, array $data): string
    {
        return preg_replace_callback(
            '/\{([\w.]+)\}/',
            function (array $match) use ($values, $data): string {
                $key = $match[1];
                $value = str_starts_with($key, 'data.') ? ($data[substr($key, 5)] ?? '') : ($values[$key] ?? $match[0]);
                return is_scalar($value) ? (string) $value : (string) json_encode($value);
            },
            $template
        );
    }

    private function matches(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern && fnmatch(strtolower($pattern), strtolower($name))) {
                return true;
            }
        }
        return false;
    }

    private function isExcludedMember(Member $member): bool
    {
        $excluded = array_map('strtolower', array_filter(static::config()->get('exclude_members') ?? []));
        return $member->Email && in_array(strtolower($member->Email), $excluded, true);
    }

    private function currentRequest(): ?HTTPRequest
    {
        $request = Controller::curr()?->getRequest();
        return $request && !$request instanceof NullHTTPRequest ? $request : null;
    }

    /**
     * Zero the last octet of IPv4, or the last 80 bits of IPv6.
     */
    private function anonymise(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return '';
        }
        $zeroBytes = strlen($packed) === 4 ? 1 : 10;
        return (string) inet_ntop(substr($packed, 0, -$zeroBytes) . str_repeat("\0", $zeroBytes));
    }

    private function clip(string $value, int $length): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $length);
    }
}
