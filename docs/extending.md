# Extending

- [Log your own events](#log-your-own-events)
- [Add data to a model's entries](#add-data-to-a-models-entries)
- [Add data to every entry](#add-data-to-every-entry)
- [Add a database column](#add-a-database-column)
- [Skip or change entries](#skip-or-change-entries)
- [Send entries elsewhere](#send-entries-elsewhere)
- [Customise the grids](#customise-the-grids)

To track your own models, no code is needed: see [Models](configuration.md#models).

Custom data is stored as JSON, shown on the entry's detail view and included in the CSV export. It is redacted and truncated like everything else, based on key names. To show a value in a grid, add a `Data.<key>` [column](configuration.md#views-and-columns) (`Data.order.total` reaches nested values).

## Log your own events

```php
use BradTipper\ActivityLog\ActivityLogger;

ActivityLogger::singleton()->log('shop.refunded', [
    'object' => $order,
    'data' => ['order_ref' => $order->Reference, 'amount' => 25.50],
]);
```

Register the event to give it a severity, a message and a name in the search dropdown:

```yaml
BradTipper\ActivityLog\ActivityLogger:
  events:
    shop.refunded:
      title: Order refunded
      category: shop
      severity: notice
      message: '{actor} refunded ${data.amount} on order {data.order_ref}'
```

Unregistered events still log, as `info`, with the category taken from the name (`shop`). Add a [view](configuration.md#views-and-columns) to give them a tab.

All keys are optional:

| Key | Value |
| --- | --- |
| `object` | The `DataObject` concerned |
| `related` | A second `DataObject` involved; the entry shows in its history too |
| `data` | Array of custom data |
| `changes` | `['Total' => ['old' => 10, 'new' => 12]]` |
| `fields` | Field names for `{fields}`, when not passing `changes` |
| `message` | Replaces the configured message |
| `actor` | A `Member`, or `null` for nobody. Defaults to the current user |
| `category`, `severity` | Override the configured values |
| `type`, `title` | Override the record's type name and title |

`log()` returns the saved entry, or `null` if it was skipped.

To skip logging for a bulk job:

```php
ActivityLogger::singleton()->withoutLogging(fn () => $importer->run());
```

## Add data to a model's entries

For simple values, use [`context`](configuration.md#models) in YAML. Otherwise add `updateActivityLogData` to the model or one of its extensions. It runs for `record.*` events.

```php
class Order extends DataObject
{
    public function updateActivityLogData(array &$data, string $action): void
    {
        $data['order_ref'] = $this->Reference;
        $data['items'] = $this->Items()->count();
    }
}
```

`$action` is `created`, `updated`, `published` and so on.

## Add data to every entry

```php
use BradTipper\ActivityLog\ActivityContextProvider;
use SilverStripe\ORM\DataObject;

class TenantContext implements ActivityContextProvider
{
    public function getActivityContext(string $event, ?DataObject $object, array $data): array
    {
        return ['tenant' => Tenant::current()?->Code];
    }
}
```

```yaml
BradTipper\ActivityLog\ActivityLogger:
  context_providers:
    tenant: App\Logging\TenantContext
```

Returned values are merged over existing data. Set a provider's key to `false` to remove it.

## Add a database column

Use a column when you need to sort, filter or search on a value.

```php
class TenantColumnExtension extends Extension
{
    private static array $db = ['Tenant' => 'Varchar(50)'];
}

class TenantStampExtension extends Extension
{
    protected function onBeforeActivityLog(ActivityLogEntry $entry): void
    {
        $entry->Tenant = Tenant::current()?->Code;
    }
}
```

```yaml
BradTipper\ActivityLog\Model\ActivityLogEntry:
  extensions:
    - App\Logging\TenantColumnExtension
  search_filters:
    Tenant: true
BradTipper\ActivityLog\ActivityLogger:
  extensions:
    - App\Logging\TenantStampExtension
BradTipper\ActivityLog\Admin\ActivityLogAdmin:
  columns:
    Tenant: Tenant
```

Run `db:build` afterwards. A column set this way is not redacted, so do not put secrets in it.

## Skip or change entries

`onBeforeActivityLog` on an `ActivityLogger` extension runs just before saving. Return `false` to drop the entry.

```php
class QuietHealthChecks extends Extension
{
    protected function onBeforeActivityLog(ActivityLogEntry $entry, array $context): ?bool
    {
        return str_starts_with((string) $entry->URL, '/health') ? false : null;
    }
}
```

## Send entries elsewhere

`onAfterActivityLog` runs after saving: alerts, SIEM, syslog and the like. It runs during the user's request, so queue anything slow.

```php
class AlertOnCritical extends Extension
{
    protected function onAfterActivityLog(ActivityLogEntry $entry, array $context): void
    {
        if ($entry->Severity === 'critical') {
            Injector::inst()->get(LoggerInterface::class)->alert($entry->Message);
        }
    }
}
```

## Customise the grids

Add an extension to `ActivityLogAdmin`:

| Method | Use |
| --- | --- |
| `updateGridFieldConfig(GridFieldConfig $config)` | Add or remove GridField components |
| `updateGridField(GridField $grid)` | Adjust the grid |
| `updateList(DataList $list)` | Restrict what is shown, e.g. per tenant. Reassign `$list`, declared as `&$list` |

`updateList` only limits what the tabs list. To control who can open an entry, add `canView($member)` to an `ActivityLogEntry` extension: return `false` to deny, or `null` to keep the default. It also decides who sees the record Activity tabs, where it is called on an empty entry.
