# Aether Publishing

A Statamic add-on that holds the publishing workflow and the entry access gate, as its own package so any add-on whose entries depend on it can reach it without the UAMS site. It is moved out of the UAMS site (`UAMS-Web/uams-statamic#1995`).

## What it provides

- `SyncEntryPublishedStatus`, which keeps an entry's `published` state in step with the site's `status_and_visibility` field when it saves, and can say whether an entry will be published before that listener has run.
- `ApplyScheduledPublishing`, the job that publishes and unpublishes entries on their scheduled dates, and its `scheduled_publishing` configuration.

- The entry access gate: a `private` entry answers 404 to anyone who may not publish its collection, and a `password_protected` one asks for its password. Neither is stored by Statamic's static cache.
- The `{{ can_view_private_entry }}` tag, for navigation that hides what a visitor cannot open.
- Restrictions by user, role and group, supplied by another package, with the `{{ can_view_entry }}` tag and the `hide_unreadable_entries` query scope. See the [reference](https://github.com/UAMS-Web/aether-publishing/wiki/Reference#restricted-entries).

Handles, field names and what the workflow and the gate do are unchanged from the site.

## Requirements

- PHP 8.4 or later
- Statamic 6.35 or later

## Installation

```bash
composer require uams-web/aether-publishing
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. The provider registers the listener on `EntrySaving` and schedules the job (every fifteen minutes by default, read in `statamic.system.display_timezone`), so the host registers neither. The schedule is configured under `scheduled_publishing.schedule` (`enabled` and `cron`). To change it, publish the configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-publishing-config
```

## Scheduling a collection

The job schedules only the collections registered with `ScheduledPublishingCollections`. An add-on registers the collection it owns, and a host registers any other from a service provider's `register()` method:

```php
$this->app->make(\UAMSWeb\Aether\Publishing\ScheduledPublishingCollections::class)->register('pages');
```

The [wiki](https://github.com/UAMS-Web/aether-publishing/wiki) has the walkthrough and the reference.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
