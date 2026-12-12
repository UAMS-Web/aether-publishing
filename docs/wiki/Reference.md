The statuses, fields, settings, permissions and log messages of the publishing workflow.

## Statuses

The listener reads `status_and_visibility` when an entry saves.

| Status | Entry is published |
| --- | --- |
| `draft` | No |
| `pending` | No |
| `scheduled` | Yes; on a dated collection the entry date is set from `date_scheduled` |
| `published` | Yes |
| `private` | Yes |

**Warning:** this add-on does not restrict who may view a `private` entry or a password-protected one. The host has to do that.

An entry with no `status_and_visibility` value keeps its own published state.

## Rules applied on save

- A change to the Published switch alone wins, and the status is brought in line with it.
- A published entry that never stored a status stays published when the field's `draft` default is filled in.
- A localization follows its origin's status, `draft` included; see [Troubleshooting](Troubleshooting.md#a-localization-does-not-follow-its-origin) for one that does not.
- A user without permission to publish the collection who chooses a live status gets `pending`.

A save with no signed-in user (the command line or an import) is never downgraded.

## Fields

| Handle | Used for |
| --- | --- |
| `status_and_visibility` | The status above |
| `date_scheduled` | The go-live date of a `scheduled` entry on a dated collection |
| `publish_at` | When the job publishes the entry |
| `unpublish_at` | When the job unpublishes the entry |

The add-on reads these by handle and ships no blueprint or fieldset.

## Settings

| Key | Environment variable | Default | Effect |
| --- | --- | --- | --- |
| `scheduled_publishing.schedule.enabled` | `SCHEDULED_PUBLISHING_SCHEDULE_ENABLED` | `true` | Whether the job is scheduled |
| `scheduled_publishing.schedule.cron` | `SCHEDULED_PUBLISHING_SCHEDULE_CRON` | `*/15 * * * *` | When the job runs, read in `statamic.system.display_timezone` (else `app.timezone`) |

The older `PEOPLE_PUBLISHING_SCHEDULE_ENABLED` and `PEOPLE_PUBLISHING_SCHEDULE_CRON` are still read when the new names are not set.

Publish the file to change it: `php artisan vendor:publish --tag=aether-publishing-config`.

## Permissions

`publish {collection} entries` is required to set a live status, to set or change `publish_at`, and to make any change to `unpublish_at`. Anyone who can edit the entry may clear `publish_at`. Super users always may.

## Log messages

| Message | Meaning |
| --- | --- |
| `Applied scheduled publishing.` | One run finished, with its counts |
| `Applied a scheduled publish.` | One entry was published; localizations published with it are not logged or counted |
| `Applied a scheduled unpublish.` | One entry was unpublished |
| `No collection is registered for scheduled publishing, so no schedule was applied.` | See [Troubleshooting](Troubleshooting.md) |
| `Ignored a stored schedule whose blueprint has no field for it.` | See [Troubleshooting](Troubleshooting.md) |
| `Could not apply a scheduled publishing change.` | One entry's save failed; the run continued |
