The publishing switches, fields, settings, permissions and log messages of the publishing workflow, and what the access gate does.

## Published and Editors Only

Since v0.4.0 an entry's state is two switches. The Editors Only field comes from `uams-web/aether-shared` 0.15 or later. **Published** is Statamic's own switch, and nothing here changes it on save. **Editors Only** (`editors_only`) limits a published entry to super users and those with `publish {collection} entries`. Statamic itself stops anyone without that permission from turning Published on in the Control Panel, and this add-on puts back their turning Editors Only off.

The `status_and_visibility` field of earlier releases is no longer read. An entry that stores `status_and_visibility: private` is public until it is converted to `editors_only: true`.

## Fields

| Handle | Used for |
| --- | --- |
| `editors_only` | Whether only editors may read the entry |
| `publish_at` | When the job publishes the entry |
| `unpublish_at` | When the job unpublishes the entry |
| `schedule_status` | What the schedule will do to the entry. Added by the add-on and never stored. Not released yet: merged after v0.5.1 |

### The Schedule column

**Not released yet:** merged after v0.5.1.

In the Control Panel, the entry listing of a registered collection has a **Schedule** column, and the edit form shows the same line. It tells a scheduled draft from an ordinary one: `Goes live Jan 5, 2027, 8:00 AM`, `Comes down Jun 30, 2027, 5:00 PM`, or both. It is empty when the schedule will change nothing, such as an unpublish time on a draft. Times are in `statamic.system.display_timezone`, and a localization shows its origin's schedule.

The add-on adds the field itself where the blueprint has `publish_at` or `unpublish_at`, so a blueprint does not list it. An editor who has saved their own columns for the collection turns it on under the listing's column settings. The collection has to be registered in a provider's `register()` method; one registered later has the column with no values.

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
| `editors_only` is on | 404, unless the user [may publish the entry](#permissions) |
| `password_protected` is on | A password prompt; the unlock is kept in the session |

The password is read from `visibility_password` and checked against its hash. The host hashes it when the entry saves; this add-on does not. Ten attempts a minute are allowed per address and entry, then the answer is `429`.

The prompt is the view `password_prompt` when the host has one, and `aether-publishing::password_prompt` otherwise.

`{{ can_view_private_entry :id="entry_id" }}` is true when the current user may view the Editors Only entry with that id.

## Restricted entries

Since v0.3.0. Another package can restrict its entries to chosen users, roles and groups. A visitor matching any of the three, or who [may publish the entry](#permissions), reads the entry. Everyone else gets a `403` with the restriction's message and nothing of the entry, before any password prompt. A restriction with three empty lists admits only those who may publish. The page is never stored by the static cache.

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
| Collection and search tags | `query_scope="hide_unreadable_entries"`, which drops Editors Only and restricted entries the visitor cannot read |
| Navigation and other links | `{{ can_view_entry :id="entry_id" }}` |
| A search suggestion filter or other PHP | `EntryAccess::canView($entry)` |
| A sitemap or feed, which every visitor reads | `EntryAccess::isRestricted($entry)`, and leave those out |

With Statamic's static caching on, a page that offers an Editors Only or restricted entry to someone who may read it is not stored. A guest's page is stored, and a signed-in visitor can be served that stored copy, so put a listing or menu that should differ for them inside `{{ nocache }}`. Do not put such a listing or menu inside a `{{ cache }}` block, `scope="user"` included: a stored fragment is replayed without asking who may read it, so the page it sits on can then be stored.

`EntryAccess` is `UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess`. The REST and GraphQL APIs do not apply it. A full static cache is served by the web server without the gate, so a package that restricts an entry invalidates the pages already cached for it.

## Permissions

Since v0.5.0. A user may publish an entry where Statamic's own publish rule says so: with `publish {collection} entries`, or, where the blueprint has an `author` field and the user is not among the entry's authors, with `publish other authors {collection} entries`. Super users and holders of `configure collections` always may.

That is required to turn `editors_only` off, to set or change `publish_at`, and to make any change to `unpublish_at`, and it decides who reads a restricted entry. A save is judged by the authors the entry had before it. Anyone who can edit the entry may clear `publish_at`.

## Log messages

| Message | Meaning |
| --- | --- |
| `Applied scheduled publishing.` | One run finished, with its counts |
| `Applied a scheduled publish.` | One entry was published; localizations published with it are not logged or counted |
| `Applied a scheduled unpublish.` | One entry was unpublished |
| `No collection is registered for scheduled publishing, so no schedule was applied.` | See [Troubleshooting](Troubleshooting.md) |
| `Ignored a stored schedule whose blueprint has no field for it.` | See [Troubleshooting](Troubleshooting.md) |
| `Could not apply a scheduled publishing change.` | One entry's save failed; the run continued |
