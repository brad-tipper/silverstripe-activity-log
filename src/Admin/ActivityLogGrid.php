<?php

namespace BradTipper\ActivityLog\Admin;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Sets up the read-only grids from the admin's YAML config.
 */
class ActivityLogGrid
{
    /**
     * A read-only grid with search.
     */
    public static function config(?int $pageLength = null): GridFieldConfig
    {
        $config = GridFieldConfig_RecordViewer::create($pageLength);
        // The record viewer has no search; the paginator must come after it to count filtered results
        $paginator = $config->getComponentByType(GridFieldPaginator::class);
        $config->removeComponent($paginator);
        $config->addComponent(GridFieldFilterHeader::create());
        $config->addComponent($paginator);

        return $config;
    }

    /**
     * Configured columns, without those set to false.
     */
    public static function columns(?array $columns = null): array
    {
        return array_filter($columns ?? ActivityLogAdmin::config()->get('columns') ?? []);
    }

    /**
     * Apply columns to a grid, including `Data.<key>` custom data columns.
     */
    public static function apply(GridField $grid, array $columns, array $exportColumns = []): void
    {
        $grid->getConfig()->getComponentByType(GridFieldDataColumns::class)?->setDisplayFields($columns);

        $custom = [];
        foreach (array_keys($columns + $exportColumns) as $column) {
            if (str_starts_with($column, 'Data.')) {
                $key = substr($column, 5);
                $custom[$column] = fn (ActivityLogEntry $entry) => $entry->dataValue($key);
            }
        }
        if ($custom) {
            $grid->addDataFields($custom);
        }
    }

    /**
     * A CSV export button, or null if exporting is off.
     */
    public static function exportButton(): ?GridFieldExportButton
    {
        if (!ActivityLogAdmin::config()->get('export')) {
            return null;
        }
        $export = Injector::inst()->createWithArgs(GridFieldExportButton::class, ['buttons-before-left']);
        $export->setExportColumns(static::exportColumns());

        return $export;
    }

    public static function exportColumns(): array
    {
        return array_filter(ActivityLogAdmin::config()->get('export_columns') ?? []);
    }

    /**
     * Everything that happened to a record, for its edit form.
     */
    public static function historyFor(DataObject $record): GridField
    {
        $key = [$record->baseClass(), $record->ID];
        $list = ActivityLogEntry::get()->where([
            '("ObjectBaseClass" = ? AND "ObjectID" = ?) OR ("RelatedBaseClass" = ? AND "RelatedID" = ?)'
                => [...$key, ...$key],
        ]);
        $title = $record instanceof Member ? 'Changes to this account' : 'Activity';

        return static::embedded('ActivityLogHistory', $title, $list, static::columns());
    }

    /**
     * Everything a member did, to any record.
     */
    public static function actionsBy(Member $member): GridField
    {
        $columns = static::columns();
        // Every row is the same user
        unset($columns['ActorName']);
        $list = ActivityLogEntry::get()->filter('MemberID', $member->ID);

        return static::embedded('ActivityLogByMember', 'What this user did', $list, $columns);
    }

    private static function embedded(string $name, string $title, DataList $list, array $columns): GridField
    {
        $config = static::config(ActivityLogAdmin::config()->get('page_length'));
        if ($export = static::exportButton()) {
            $config->addComponent($export);
        }
        $grid = GridField::create($name, $title, $list, $config);
        static::apply($grid, $columns, static::exportColumns());

        return $grid;
    }
}
