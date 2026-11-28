# Configuration

All settings are YAML. Start your file with this header so it overrides the module:

```yaml
---
Name: activity-log-project
After: 'silverstripe-activity-log/*'
---
```

Flush after changing it. Defaults are in [`_config/`](../_config/).

Silverstripe merges config: maps merge by key and **lists are appended to**. To remove a column, view, filter or model, set its key to `false`.

## Logger

Under `BradTipper\ActivityLog\ActivityLogger`:

| Option | Default | Meaning |
| --- | --- | --- |
| `enabled` | `true` | Master switch |
| `log_cli` | `true` | Log tasks, queued jobs and other command line activity |
| `retention_days` | `365` | How long entries are kept. `0` keeps everything |
| `prune_schedule` | `tomorrow 02:00` | When the prune job next runs; `false` turns it off. See [retention](../README.md#retention) |
| `record_ip` | `true` | Store the IP address |
| `anonymise_ip` | `false` | Zero the last octet (IPv4) or last 80 bits (IPv6) |
| `record_user_agent` | `true` | Store the browser's user agent |
| `max_value_length` | `2000` | Longer values are truncated. `0` for no limit |
| `throw_errors` | `false` | Throw logging errors instead of writing them to the error log |
| `exclude_events` | `[]` | Event names, wildcards allowed: `record.*` |
| `exclude_members` | `[]` | Email addresses of users whose actions are skipped |
| `exclude_ips` | `[]` | IP addresses or CIDR ranges to skip |
| `redact_fields` | passwords, tokens, secrets, keys | Field and data key patterns whose values are never stored |
| `ignore_fields` | `ID`, `LastEdited`, ... | Fields never reported as changes |

## Events

Change an event's `severity` (`info`, `notice`, `warning`, `critical`), `category`, `title` or `message`, or turn it off:

```yaml
BradTipper\ActivityLog\ActivityLogger:
  events:
    auth.login:
      enabled: false
    record.deleted:
      severity: critical
```

| Event | When |
| --- | --- |
| `record.created`, `record.updated`, `record.deleted` | A tracked record is written or deleted |
| `record.published`, `record.unpublished`, `record.archived` | Versioned records |
| `record.restored` | A page is restored from the archive |
| `record.rolled_back` | Reverted to an earlier version or to the live one |
| `relation.added`, `relation.removed` | A tracked many_many changes, e.g. group membership |
| `auth.login`, `auth.logout` | Sign in and out |
| `auth.login_failed`, `auth.locked_out` | Bad credentials, account lockout |
| `auth.password_changed`, `auth.password_reset_requested` | Password activity |
| `form.submitted` | A UserForm is submitted |
| `system.build` | `db:build` ran. Records written during the build are not logged |

Messages can use `{actor}`, `{type}`, `{object}`, `{fields}` and `{data.<key>}`.

## Models

`ActivityLogger.models` lists the classes to track. Subclasses inherit their parent's options, and the most specific class wins.

```yaml
BradTipper\ActivityLog\ActivityLogger:
  models:
    App\Model\Product: true            # track with defaults
    App\Model\Order:
      category: shop                   # used by the views and search
      label: Customer order            # name used in messages
      title_field: Reference           # names the record; default is getTitle()
      events:                          # everything is on unless set to false
        updated: false
      severity:                        # per action
        deleted: critical
      ignore_fields:                   # changes to these alone are not logged
        - Sort
      record_changes: false            # name the changed fields, but store no values
      relations:                       # many_many relations to watch
        - Tags
      context:                         # extra data, as a path of methods, relations or fields
        customer: Customer.Email
      history_tab: true                # adds an Activity tab to the record's CMS form
    SilverStripe\Assets\File: false    # stop tracking, including subclasses
```

Actions for `events` and `severity`: `created`, `updated`, `deleted`, `published`, `unpublished`, `archived`, `restored`, `rolled_back`, `relation_added`, `relation_removed`.

`history_tab` needs a CMS form with tabs. It does not appear in Elemental's inline block editor or the file manager, so leave it off for blocks and files.

For example, to stop logging page publishes:

```yaml
    SilverStripe\CMS\Model\SiteTree:
      events:
        published: false
```

## Views and columns

Under `BradTipper\ActivityLog\Admin\ActivityLogAdmin`. Each view is a tab with its own GridField.

```yaml
BradTipper\ActivityLog\Admin\ActivityLogAdmin:
  menu_title: Audit trail
  url_segment: audit-trail
  page_length: 100
  export: false                  # hide the CSV export button
  member_actions: false          # hide "What this user did" on member records
  columns:                       # applies to every view and the Activity tabs
    IP: false                    # hide a column
    Data.order_ref: Order        # show a custom data value
  views:
    forms: false                 # remove a tab
    shop:                        # add a tab
      title: Shop
      filters:                   # any DataList filter
        Category: shop
        Severity:
          - warning
          - critical
      sort: 'Created ASC'
      columns:                   # replaces the shared columns for this tab
        Created.Nice: When
        ActorName: User
        Message: What happened
        Data.order_ref: Order
```

Column names are `ActivityLogEntry` fields (`Created.Nice`, `SeverityTitle`, `Category`, `Event`, `Message`, `ActorName`, `ActorEmail`, `ObjectTitle`, `ObjectClass`, `IP`, `UserAgent`, `Source`, `URL`) or `Data.<key>`. New columns appear after existing ones; to reorder, set `columns` on the view. `Data.<key>` columns cannot be sorted.

`export_columns` sets what the CSV contains. Custom data is in `ExtraData`; add `Data.<key>: Heading` to give a value its own column. Do not use `Data` as a heading.

## Search filters

```yaml
BradTipper\ActivityLog\Model\ActivityLogEntry:
  search_filters:
    IP: false
```

Available: `Created` (date range), `Event`, `Category`, `Severity`, `ActorName`, `ObjectTitle`, `IP`, plus any [column you add](extending.md#add-a-database-column).
