The statuses, fields, settings, permissions and log messages of the publishing workflow, and what the access gate does.

## Statuses

The listener reads `status_and_visibility` when an entry saves.

| Status | Entry is published |
| --- | --- |
| `draft` | No |
| `pending` | No |
| `scheduled` | Yes; on a dated collection the entry date is set from `date_scheduled` |
| `published` | Yes |
| `private` | Yes |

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

## Access gate

Since v0.2.0. The gate runs on every route that carries the `statamic.web` middleware, which includes Statamic's front-end pages, ahead of the static cache middleware.

| Entry | What a visitor gets |
| --- | --- |
| `status_and_visibility` is `private` | 404, unless the user is a super user or has `publish {collection} entries` |
| `password_protected` is on | A password prompt; the unlock is kept in the session |

The password is read from `visibility_password` and checked against its hash. The host hashes it when the entry saves; this add-on does not. Ten attempts a minute are allowed per address and entry, then the answer is `429`.

The prompt is the view `password_prompt` when the host has one, and `aether-publishing::password_prompt` otherwise.

`{{ can_view_private_entry :id="entry_id" }}` is true when the current user may view the `private` entry with that id.

## Restricted entries

Since v0.3.0. Another package can restrict its entries to chosen users, roles and groups. A visitor matching any of the three, or with `publish {collection} entries`, reads the entry. Everyone else gets a `403` with the restriction's message and nothing of the entry, before any password prompt. A restriction with three empty lists admits only those who may publish. The page is never stored by the static cache.

The refusal is the view `restricted_content` when the host has one, and `aether-publishing::restricted_content` otherwise. It receives `entry` and `message`.

A package supplies restrictions by implementing `UAMSWeb\Aether\Publishing\Contracts\SuppliesEntryRestrictions` and tagging the class in its service provider:

```php
$this->app->tag([MyRestrictions::class], SuppliesEntryRestrictions::TAG);
```

`restrictionFor()` answers for one entry, and `restrictedEntryIds()` names every entry it restricts, so listings can drop them. Where more than one package restricts an entry, a visitor must be admitted by each.

### Listings, search, navigation and sitemaps

The gate covers an entry's own page. Each place that lists entries has to leave them out itself:

| Where | What to use |
| --- | --- |
| Collection and search tags | `query_scope="hide_unreadable_entries"`, which drops `private` and restricted entries the visitor cannot read |
| Navigation and other links | `{{ can_view_entry :id="entry_id" }}` |
| A search suggestion filter or other PHP | `EntryAccess::canView($entry)` |
| A sitemap or feed, which every visitor reads | `EntryAccess::isRestricted($entry)`, and leave those out |

With Statamic's static caching on, a page that offers a `private` or restricted entry to someone who may read it is not stored. A guest's page is stored, and a signed-in visitor can be served that stored copy, so put a listing or menu that should differ for them inside `{{ nocache }}`. Do not put such a listing or menu inside a `{{ cache }}` block, `scope="user"` included: a stored fragment is replayed without asking who may read it, so the page it sits on can then be stored.

`EntryAccess` is `UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess`. The REST and GraphQL APIs do not apply it. A full static cache is served by the web server without the gate, so a package that restricts an entry invalidates the pages already cached for it.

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
