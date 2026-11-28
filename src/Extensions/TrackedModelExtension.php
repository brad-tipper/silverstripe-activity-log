<?php

namespace BradTipper\ActivityLog\Extensions;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Admin\ActivityLogAdmin;
use BradTipper\ActivityLog\Admin\ActivityLogGrid;
use BradTipper\ActivityLog\Model\ActivityLogEntry;
use BradTipper\ActivityLog\ModelOptions;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\RelationList;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use Throwable;

/**
 * Applied to every DataObject; only does something for classes listed in `ActivityLogger.models`.
 *
 * Versioned operations are built from ordinary writes and deletes, so those inner calls are
 * ignored and each operation is logged once under its own name.
 *
 * @extends Extension<DataObject>
 */
class TrackedModelExtension extends Extension
{
    /** @var array<int, bool> object id => whether the write in progress creates the record */
    private static array $creating = [];

    /** @var array<int, int> object id => depth of stage copies (publish, rollback) */
    private static array $copying = [];

    /** @var array<string, bool> records being archived or restored */
    private static array $busy = [];

    protected function onBeforeWrite(): void
    {
        self::$creating[spl_object_id($this->owner)] = !$this->owner->isInDB();
    }

    protected function onAfterWrite(): void
    {
        $id = spl_object_id($this->owner);
        $isNew = self::$creating[$id] ?? false;
        unset(self::$creating[$id]);

        if (!empty(self::$copying[$id]) || !empty(self::$busy[$this->recordKey()])) {
            return;
        }
        $action = $isNew ? 'created' : 'updated';
        $options = $this->optionsFor($action);
        if ($options === null) {
            return;
        }

        $changes = $this->changes($options);
        if (!$isNew && !$changes) {
            return;
        }
        $values = ($options['record_changes'] ?? true) ? $changes : [];
        $this->record($action, $options, $values, [], array_keys($changes));
    }

    protected function onAfterSkippedWrite(): void
    {
        unset(self::$creating[spl_object_id($this->owner)]);
    }

    protected function onBeforeWriteToStage(): void
    {
        $id = spl_object_id($this->owner);
        self::$copying[$id] = (self::$copying[$id] ?? 0) + 1;
    }

    protected function onAfterWriteToStage(): void
    {
        $id = spl_object_id($this->owner);
        if (--self::$copying[$id] <= 0) {
            unset(self::$copying[$id]);
        }
    }

    protected function onAfterDelete(): void
    {
        // A delete from the live stage is an unpublish, and archiving is logged on its own
        if (!empty(self::$busy[$this->recordKey()]) || $this->isLiveStageDelete()) {
            return;
        }
        $this->recordAction('deleted');
    }

    protected function onAfterPublish(): void
    {
        $this->recordAction('published');
    }

    protected function onAfterUnpublish(): void
    {
        if (empty(self::$busy[$this->recordKey()])) {
            $this->recordAction('unpublished');
        }
    }

    protected function onBeforeArchive(): void
    {
        self::$busy[$this->recordKey()] = true;
    }

    protected function onAfterArchive(): void
    {
        unset(self::$busy[$this->recordKey()]);
        $this->recordAction('archived');
    }

    protected function onBeforeRestoreToStage(): void
    {
        self::$busy[$this->recordKey()] = true;
    }

    protected function onAfterRestoreToStage(): void
    {
        unset(self::$busy[$this->recordKey()]);
        $this->recordAction('restored');
    }

    protected function onAfterRollbackSingle($version = null): void
    {
        $options = $this->optionsFor('rolled_back');
        if ($options !== null) {
            $this->record('rolled_back', $options, [], ['version' => $version ?? $this->owner->Version]);
        }
    }

    /**
     * Log changes to configured many_many relations, such as group membership.
     */
    protected function updateManyManyComponents(&$list): void
    {
        $this->watchRelationList($list);
    }

    /**
     * Member::Groups() builds its own list.
     */
    protected function updateGroups(&$list): void
    {
        $this->watchRelationList($list);
    }

    /**
     * An Activity tab: for members, what they did; for models with `history_tab`, what happened to the record.
     */
    protected function updateCMSFields(FieldList $fields): void
    {
        if (!$this->owner->isInDB() || !$fields->fieldByName('Root')) {
            return;
        }
        $showActions = $this->owner instanceof Member && ActivityLogAdmin::config()->get('member_actions');
        $showHistory = !empty(ModelOptions::for(get_class($this->owner))['history_tab']);
        if ((!$showActions && !$showHistory) || !ActivityLogEntry::singleton()->canView()) {
            return;
        }

        if ($showActions) {
            $fields->addFieldToTab('Root.Activity', ActivityLogGrid::actionsBy($this->owner));
        }
        if ($showHistory) {
            $fields->addFieldToTab('Root.Activity', ActivityLogGrid::historyFor($this->owner));
        }
    }

    private function watchRelationList(mixed $list): void
    {
        if (!$list instanceof RelationList || !method_exists($list, 'getJoinTable')) {
            return;
        }
        $ownerClass = get_class($this->owner);
        $options = ModelOptions::for($ownerClass);
        if (empty($options['relations'])) {
            return;
        }

        $relation = null;
        foreach ($options['relations'] as $name) {
            $component = DataObject::getSchema()->manyManyComponent($ownerClass, $name);
            $join = $component['join'] ?? null;
            if (!$join) {
                continue;
            }
            // A "through" join is a class rather than a table name
            $table = is_a($join, DataObject::class, true) ? DataObject::getSchema()->tableName($join) : $join;
            if ($table === $list->getJoinTable()) {
                $relation = $name;
                break;
            }
        }
        if ($relation === null) {
            return;
        }

        $list->addCallbacks()->add(
            static function (RelationList $changed, $item) use ($ownerClass, $relation): void {
                self::recordRelation('added', $ownerClass, $relation, $changed, [$item]);
            }
        );
        $list->removeCallbacks()->add(
            static function (RelationList $changed, array $ids) use ($ownerClass, $relation): void {
                self::recordRelation('removed', $ownerClass, $relation, $changed, $ids);
            }
        );
    }

    private static function recordRelation(
        string $action,
        string $ownerClass,
        string $relation,
        RelationList $list,
        array $items
    ): void {
        $options = ModelOptions::for($ownerClass);
        if ($options === null || ($options['events']['relation_' . $action] ?? true) === false) {
            return;
        }
        $logger = ActivityLogger::singleton();

        foreach ((array) $list->getForeignID() as $ownerID) {
            $owner = DataObject::get($ownerClass)->byID($ownerID);
            if (!$owner) {
                continue;
            }
            foreach ($items as $item) {
                if (!$item instanceof DataObject) {
                    $item = DataObject::get($list->dataClass())->byID($item) ?? (int) $item;
                }
                $isRecord = $item instanceof DataObject;
                $logger->log('relation.' . $action, [
                    'object' => $owner,
                    'related' => $isRecord ? $item : null,
                    'category' => $options['category'] ?? 'relation',
                    'severity' => $options['severity']['relation_' . $action] ?? null,
                    'type' => $options['label'] ?? $owner->i18n_singular_name(),
                    'title' => $logger->titleOf($owner, $options['title_field'] ?? null),
                    'data' => [
                        'relation' => $relation,
                        'item_class' => $isRecord ? get_class($item) : $list->dataClass(),
                        'item_id' => $isRecord ? (int) $item->ID : $item,
                        'item_type' => DataObject::singleton($list->dataClass())->i18n_singular_name(),
                        'item' => $isRecord ? $logger->titleOf($item) : '#' . $item,
                    ],
                ]);
            }
        }
    }

    /**
     * The model's options, or null if this action is not tracked.
     */
    private function optionsFor(string $action): ?array
    {
        $options = ModelOptions::for(get_class($this->owner));
        if ($options === null || ($options['events'][$action] ?? true) === false) {
            return null;
        }
        return $options;
    }

    private function recordAction(string $action): void
    {
        $options = $this->optionsFor($action);
        if ($options !== null) {
            $this->record($action, $options);
        }
    }

    private function record(
        string $action,
        array $options,
        array $changes = [],
        array $data = [],
        array $changedFields = []
    ): void {
        $owner = $this->owner;
        $logger = ActivityLogger::singleton();

        foreach ($options['context'] ?? [] as $key => $path) {
            $value = $path ? $this->resolve($owner, $path) : null;
            if ($value !== null && $value !== '') {
                $data[$key] = $value;
            }
        }
        // Models and their extensions can add or change data
        $owner->invokeWithExtensions('updateActivityLogData', $data, $action);

        $context = [
            'object' => $owner,
            'category' => $options['category'] ?? 'content',
            'type' => $options['label'] ?? $owner->i18n_singular_name(),
            'title' => $logger->titleOf($owner, $options['title_field'] ?? null),
            'changes' => $changes,
            'data' => $data,
        ];
        if (isset($options['severity'][$action])) {
            $context['severity'] = $options['severity'][$action];
        }
        // Name the changed fields even when their values are not being stored
        if ($changedFields) {
            $context['fields'] = $changedFields;
        }

        $logger->log('record.' . $action, $context);
    }

    private function changes(array $options): array
    {
        $ignored = array_flip(array_merge(
            ActivityLogger::config()->get('ignore_fields') ?? [],
            $options['ignore_fields'] ?? []
        ));
        $logger = ActivityLogger::singleton();
        $changes = [];

        foreach ($this->owner->getChangedFields(true, DataObject::CHANGE_VALUE) as $field => $change) {
            // Loose comparison of stored forms: null, '', 0 and false all mean "empty"
            $unchanged = $this->comparable($change['before']) === $this->comparable($change['after']);
            if (isset($ignored[$field]) || $unchanged) {
                continue;
            }
            $redact = $logger->isRedacted($field, $options['redact_fields'] ?? []);
            $changes[$field] = [
                'old' => $redact ? '[redacted]' : $change['before'],
                'new' => $redact ? '[redacted]' : $change['after'],
            ];
        }

        return $changes;
    }

    private function comparable(mixed $value): string
    {
        if ($value === null || $value === false || $value === 0 || $value === '0') {
            return '';
        }
        return is_scalar($value) ? (string) $value : serialize($value);
    }

    /**
     * Follow a dotted path of methods, relations and fields, e.g. "getPage.Title".
     */
    private function resolve(DataObject $object, string $path): ?string
    {
        try {
            $value = $object;
            foreach (explode('.', $path) as $part) {
                if (!is_object($value)) {
                    return null;
                }
                $value = $value->hasMethod($part) ? $value->$part() : $value->$part;
            }
            return is_scalar($value) ? (string) $value : null;
        } catch (Throwable) {
            // Context is a nicety; a broken relation must not stop the entry
            return null;
        }
    }

    private function isLiveStageDelete(): bool
    {
        return $this->owner->hasExtension(Versioned::class)
            && $this->owner->hasStages()
            && Versioned::get_stage() === Versioned::LIVE;
    }

    private function recordKey(): string
    {
        return $this->owner->baseClass() . '#' . ($this->owner->ID ?: $this->owner->OldID);
    }
}
