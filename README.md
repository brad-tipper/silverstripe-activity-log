> **Beta:** this repo is considered beta and should not be used in production.

# silverstripe-activity-log

[![CI](https://github.com/brad-tipper/silverstripe-activity-log/actions/workflows/ci.yml/badge.svg)](https://github.com/brad-tipper/silverstripe-activity-log/actions/workflows/ci.yml)

An activity and audit log for Silverstripe: who did what, when, and from where. Think [WP Activity Log](https://wordpress.org/plugins/wp-security-audit-log/), configured entirely in YAML.

To log the emails your site sends, add its sister module, [silverstripe-email-log](https://github.com/brad-tipper/silverstripe-email-log).

Silverstripe 6, PHP 8.3+. Uses [Queued Jobs](https://github.com/symbiote/silverstripe-queuedjobs), which Composer installs with it.

## Install

The package is not on Packagist, so add its repository first:

```sh
composer config repositories.activity-log vcs https://github.com/brad-tipper/silverstripe-activity-log
composer require bradtipper/silverstripe-activity-log:^0.1
vendor/bin/sake db:build --flush
```

It starts logging straight away. Find it under **Activity log** in the CMS. To have old entries removed, make sure the [job queue runs](#retention).

## What is logged

| Area | Events |
| --- | --- |
| Pages and Elemental blocks | created, updated, deleted, published, unpublished, archived, restored, rolled back |
| Files, site settings | created, updated, deleted, and publishing where it applies |
| Logins | login, logout, failed login, lockout, password change, password reset request |
| Users and permissions | members, groups, roles, permission grants, group membership |
| UserForms | form, field and recipient changes, submissions, deleted submissions |
| System | database builds |

Packages you do not have installed are ignored.

Each entry records the user, time, IP address, user agent, request path, the affected record and the old and new value of each changed field. One CMS action makes one entry: publishing does not also log the writes it makes internally. Saves that change nothing are skipped.

## In the CMS

- **Tabs** for All activity, Security, Content and Forms, each a GridField you can [change or add to](docs/configuration.md#views-and-columns).
- **Search** by date range, event, category, severity, user, record or IP address.
- **Detail view** with a before and after table.
- **CSV export** of whatever the current tab and search show.
- **Activity tab** on pages, members, groups and site settings.
- **Per member**, that tab shows **what this user did** to any record, and **changes to this account**, including group membership changed from either side.

## Who did it

Every entry stores the acting user's ID, name and email, so it still reads correctly after the account is deleted. A queued job's changes belong to the member the job runs as. Other command line activity is recorded as `System`, and visitors who are not signed in as `Anonymous`. Settings such as `exclude_members` and `log_cli` turn tracking off where you choose.

Access needs the "Access to 'Activity log' section" permission (administrators have it). Entries cannot be added, edited or deleted in the CMS.

## Configure

Put your YAML in `app/_config/activity-log.yml`. The `After` line is required, otherwise the module's defaults win.

```yaml
---
Name: activity-log-project
After: 'silverstripe-activity-log/*'
---
BradTipper\ActivityLog\ActivityLogger:
  retention_days: 90
  anonymise_ip: true
  exclude_events:
    - auth.logout
  models:
    App\Model\Product: true       # track your own model
    SilverStripe\Assets\File: false   # stop tracking files
```

See [configuration](docs/configuration.md) for every option, and [extending](docs/extending.md) to log your own events and add custom data.

## Retention

Entries are kept for `retention_days` (default 365, `0` for ever). A queued job removes older ones. `db:build` queues it, and each run queues the next.

```yaml
BradTipper\ActivityLog\ActivityLogger:
  retention_days: 90
  prune_schedule: 'next sunday 03:00'   # default: 'tomorrow 02:00'. false turns it off
```

`prune_schedule` is a [PHP relative time](https://www.php.net/manual/en/datetime.formats.php#datetime.formats.relative), worked out from when the job is queued or runs, in PHP's time zone. For example `'tomorrow 02:00'` (daily), `'+6 hours'` or `'first day of next month 04:00'` (monthly). It is not a cron expression. A value that does not give a future time is reported to the error log and `'tomorrow 02:00'` is used.

Run `db:build` after changing it, to reschedule the waiting job. A paused job is left alone, and if a run fails the next one is still queued.

**Jobs only run if the queue is processed.** If your site does not already do this for Queued Jobs, add a cron entry:

```cron
* * * * * cd /path/to/site && vendor/bin/sake tasks:ProcessJobQueueTask
```

See and run the job under **Jobs** in the CMS. To prune by hand:

```sh
vendor/bin/sake tasks:prune-activity-log              # uses retention_days
vendor/bin/sake tasks:prune-activity-log --days=30
```

## Privacy and security

- Passwords, hashes, salts and tokens are never stored. Fields and data keys matching `redact_fields` show as `[redacted]`.
- Query strings are not stored, so password reset and login tokens stay out of the log.
- Form submissions are logged without the submitted values.
- Failed logins store the username as typed. Someone who types a password into that box will have it logged.
- IP addresses, user agents, names and email addresses are personal data. Set `retention_days`, `anonymise_ip`, `record_ip` and `record_user_agent` to suit your privacy policy.
- Behind a proxy or CDN, [configure trusted proxies](https://docs.silverstripe.org/en/6/developer_guides/security/secure_coding/#request-hostname-forgery) or every entry will show the proxy's IP address.

## Limitations

- Only changes made through the ORM are seen. Raw SQL and direct file edits are not.
- Failed logins rely on core login recording, which is active while `Security.login_recording` or `Member.lock_out_after_incorrect_logins` (on by default) is set.
- The log lives in your site's database. Anyone with database access can change it. To keep a copy elsewhere, [forward entries](docs/extending.md#send-entries-elsewhere).
- A logging failure is written to the error log and does not stop the user's action.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the tests and pull requests, and [SECURITY.md](SECURITY.md) to report a vulnerability.

## Licence

BSD-3-Clause. See [LICENSE](LICENSE).
