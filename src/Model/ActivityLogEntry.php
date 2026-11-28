<?php

namespace BradTipper\ActivityLog\Model;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Admin\ActivityLogAdmin;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Filters\ExactMatchFilter;
use SilverStripe\ORM\Filters\PartialMatchFilter;
use SilverStripe\ORM\Filters\WithinRangeFilter;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * One logged event. Read-only in the CMS; removed only by the prune task.
 *
 * @property string $Event
 * @property string $Category
 * @property string $Severity
 * @property string $Message
 * @property string $ObjectClass
 * @property string $ObjectBaseClass
 * @property int $ObjectID
 * @property string $ObjectTitle
 * @property string $ActorName
 * @property string $ActorEmail
 * @property string $IP
 * @property string $UserAgent
 * @property string $Source
 * @property string $Method
 * @property string $URL
 * @property string $Changes
 * @property string $ExtraData
 * @property int $MemberID
 * @method Member Member()
 */
class ActivityLogEntry extends DataObject
{
    private static string $table_name = 'ActivityLogEntry';

    private static string $singular_name = 'Activity log entry';

    private static string $plural_name = 'Activity log entries';

    private static array $db = [
        'Event' => 'Varchar(100)',
        'Category' => 'Varchar(50)',
        'Severity' => 'Varchar(20)',
        'Message' => 'Text',
        'ObjectClass' => 'Varchar(255)',
        'ObjectBaseClass' => 'Varchar(255)',
        'ObjectID' => 'Int',
        'ObjectTitle' => 'Varchar(255)',
        // A second record involved, such as the member added to a group
        'RelatedBaseClass' => 'Varchar(255)',
        'RelatedID' => 'Int',
        'ActorName' => 'Varchar(255)',
        'ActorEmail' => 'Varchar(255)',
        'IP' => 'Varchar(45)',
        'UserAgent' => 'Varchar(500)',
        'Source' => 'Varchar(10)',
        'Method' => 'Varchar(10)',
        'URL' => 'Varchar(2048)',
        'Changes' => 'Text',
        'ExtraData' => 'Text',
    ];

    private static array $has_one = [
        'Member' => Member::class,
    ];

    private static array $indexes = [
        'Created' => true,
        'Event' => true,
        'Category' => true,
        'Severity' => true,
        'Record' => ['type' => 'index', 'columns' => ['ObjectBaseClass', 'ObjectID']],
        'Related' => ['type' => 'index', 'columns' => ['RelatedBaseClass', 'RelatedID']],
        'MemberID' => true,
    ];

    private static string $default_sort = '"Created" DESC, "ID" DESC';

    private static array $summary_fields = [
        'Created.Nice' => 'When',
        'SeverityTitle' => 'Severity',
        'ActorName' => 'User',
        'Message' => 'Activity',
    ];

    private static array $severities = [
        'info' => 'Info',
        'notice' => 'Notice',
        'warning' => 'Warning',
        'critical' => 'Critical',
    ];

    public function canView($member = null)
    {
        $extended = $this->extendedCan(__FUNCTION__, $member);
        if ($extended !== null) {
            return $extended;
        }
        return Permission::check('CMS_ACCESS_' . ActivityLogAdmin::class, 'any', $member);
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    public function canEdit($member = null)
    {
        return false;
    }

    public function canDelete($member = null)
    {
        return false;
    }

    public function getTitle()
    {
        return $this->Message;
    }

    public function getSeverityTitle(): string
    {
        return static::config()->get('severities')[$this->Severity] ?? ucfirst((string) $this->Severity);
    }

    public function getJSON(string $field): array
    {
        $value = json_decode((string) $this->getField($field), true);
        return is_array($value) ? $value : [];
    }

    public function setJSON(string $field, array $value): static
    {
        $this->setField($field, $value
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : null);
        return $this;
    }

    /**
     * A value from the custom data, by dotted key, as text.
     */
    public function dataValue(string $key): string
    {
        $value = $this->getJSON('ExtraData');
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return '';
            }
            $value = $value[$part];
        }
        return $this->display($value);
    }

    public function searchableFields()
    {
        $available = [
            'Created' => [
                'title' => 'Date',
                'filter' => WithinRangeFilter::class,
                'field' => DateField::class,
                'dataType' => DBDatetime::class,
                'rangeFromDefault' => DBDatetime::getMinValue(),
                'rangeToDefault' => DBDatetime::getMaxValue(),
            ],
            'Event' => ['title' => 'Event', 'filter' => ExactMatchFilter::class],
            'Category' => ['title' => 'Category', 'filter' => ExactMatchFilter::class],
            'Severity' => ['title' => 'Severity', 'filter' => ExactMatchFilter::class],
            'ActorName' => ['title' => 'User', 'filter' => PartialMatchFilter::class],
            'ObjectTitle' => ['title' => 'Record', 'filter' => PartialMatchFilter::class],
            'IP' => ['title' => 'IP address', 'filter' => PartialMatchFilter::class],
        ];
        $enabled = array_filter(static::config()->get('search_filters') ?? []);
        $fields = array_intersect_key($available, $enabled);

        // Fields added by your own extensions can be switched on in `search_filters` too
        foreach (array_diff_key($enabled, $available) as $name => $ignored) {
            if ($this->hasDatabaseField($name)) {
                $fields[$name] = ['title' => $this->fieldLabel($name), 'filter' => PartialMatchFilter::class];
            }
        }

        // Used by the quick search box
        foreach ($fields as $name => &$spec) {
            $spec['general'] = in_array($name, ['ActorName', 'ObjectTitle', 'IP'], true);
        }
        unset($spec);
        $fields['Message'] = ['title' => 'Activity', 'filter' => PartialMatchFilter::class, 'general' => true];

        $this->extend('updateSearchableFields', $fields);
        return $fields;
    }

    public function scaffoldSearchFields($_params = null)
    {
        $fields = parent::scaffoldSearchFields($_params);

        $events = [];
        foreach (ActivityLogger::config()->get('events') ?? [] as $name => $definition) {
            if ($definition) {
                $events[$name] = ($definition['title'] ?? $name) . " ({$name})";
            }
        }

        $options = [
            'Event' => $events + $this->usedValues('Event'),
            'Category' => $this->usedValues('Category'),
            'Severity' => static::config()->get('severities'),
        ];
        foreach ($options as $name => $source) {
            if ($fields->dataFieldByName($name)) {
                $title = $fields->dataFieldByName($name)->Title();
                $fields->replaceField($name, DropdownField::create($name, $title, $source)->setEmptyString('Any'));
            }
        }

        return $fields;
    }

    public function getCMSFields()
    {
        $main = Tab::create('Main', 'Details');
        $fields = FieldList::create(TabSet::create('Root', $main));

        $record = $this->ObjectClass
            ? trim("{$this->ObjectTitle} ({$this->ObjectClass} #{$this->ObjectID})")
            : '';
        $details = [
            'When' => $this->dbObject('Created')->Nice(),
            'Activity' => $this->Message,
            'Severity' => $this->getSeverityTitle(),
            'Category' => $this->Category,
            'Event' => $this->Event,
            'User' => trim($this->ActorName . ($this->ActorEmail ? " <{$this->ActorEmail}>" : '')),
            'Record' => $record,
            'IP address' => $this->IP,
            'Source' => $this->Source,
            'Request' => trim("{$this->Method} {$this->URL}"),
            'User agent' => $this->UserAgent,
        ];
        foreach ($details as $label => $value) {
            if ((string) $value !== '') {
                $name = 'Detail' . preg_replace('/\W/', '', $label);
                $main->push(ReadonlyField::create($name, $label, (string) $value));
            }
        }

        if ($changes = $this->getJSON('Changes')) {
            $main->push(LiteralField::create('ChangesTable', $this->changesTable($changes)));
        }
        if ($data = $this->getJSON('ExtraData')) {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $main->push(TextareaField::create('DetailData', 'Data', $json)
                ->setRows(min(20, substr_count($json, "\n") + 1))
                ->setReadonly(true));
        }

        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    private function changesTable(array $changes): string
    {
        $rows = '';
        foreach ($changes as $field => $change) {
            $cells = [$field, $this->display($change['old'] ?? null), $this->display($change['new'] ?? null)];
            $rows .= '<tr><th scope="row">' . Convert::raw2xml((string) array_shift($cells)) . '</th>';
            foreach ($cells as $cell) {
                $rows .= '<td style="white-space:pre-wrap;word-break:break-word">' . Convert::raw2xml($cell) . '</td>';
            }
            $rows .= '</tr>';
        }
        return '<h3>Changes</h3><table class="table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr>'
            . "</thead><tbody>{$rows}</tbody></table>";
    }

    private function display(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }

    private function usedValues(string $column): array
    {
        $values = array_filter(static::get()->sort($column)->columnUnique($column));
        return $values ? array_combine($values, $values) : [];
    }
}
