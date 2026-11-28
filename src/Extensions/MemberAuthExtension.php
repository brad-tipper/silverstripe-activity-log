<?php

namespace BradTipper\ActivityLog\Extensions;

use BradTipper\ActivityLog\ActivityLogger;
use SilverStripe\Core\Extension;
use SilverStripe\Security\Member;

/**
 * Logins, logouts, failures, lockouts and password changes.
 *
 * @extends Extension<Member>
 */
class MemberAuthExtension extends Extension
{
    /** @var array<int, bool> */
    private static array $creating = [];

    protected function onAfterMemberLoggedIn(): void
    {
        $this->record('auth.login', $this->owner);
    }

    protected function onAfterMemberLoggedOut(): void
    {
        $this->record('auth.logout', $this->owner);
    }

    protected function onAuthenticationFailed($data = []): void
    {
        $this->record('auth.login_failed', null, [
            'identifier' => $this->identifier($data) ?: (string) $this->owner->Email,
        ]);
    }

    protected function onAuthenticationFailedUnknownUser($data = []): void
    {
        // Called on a singleton, so there is no member to attach
        ActivityLogger::singleton()->log('auth.login_failed', [
            'actor' => null,
            'data' => ['identifier' => $this->identifier($data), 'unknown_account' => true],
        ]);
    }

    protected function onRegisterFailedLogin(): void
    {
        if ($this->owner->isChanged('LockedOutUntil') && $this->owner->LockedOutUntil) {
            $this->record('auth.locked_out', null, ['locked_until' => $this->owner->LockedOutUntil]);
        }
    }

    protected function onBeforeWrite(): void
    {
        self::$creating[spl_object_id($this->owner)] = !$this->owner->isInDB();
    }

    protected function onAfterWrite(): void
    {
        $id = spl_object_id($this->owner);
        $isNew = self::$creating[$id] ?? false;
        unset(self::$creating[$id]);

        if ($isNew || !isset($this->owner->getChangedFields(['Password'], Member::CHANGE_VALUE)['Password'])) {
            return;
        }
        $actor = ActivityLogger::singleton()->currentUser();
        $this->record('auth.password_changed', $actor, [
            'by_self' => !$actor || (int) $actor->ID === (int) $this->owner->ID,
        ]);
    }

    private function record(string $event, ?Member $actor, array $data = []): void
    {
        ActivityLogger::singleton()->log($event, [
            'object' => $this->owner,
            'actor' => $actor,
            'data' => $data,
        ]);
    }

    private function identifier(mixed $data): string
    {
        $value = is_array($data) ? ($data['Email'] ?? '') : '';
        return is_string($value) ? mb_substr($value, 0, 255) : '';
    }
}
