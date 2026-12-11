# Aether Publishing

A Statamic add-on that holds the save-time publishing workflow, as its own package so any add-on whose entries depend on it can reach it without the UAMS site. It is moved out of the UAMS site (`UAMS-Web/uams-statamic#1995`).

## What it provides

- `SyncEntryPublishedStatus`, which keeps an entry's `published` state in step with the site's `status_and_visibility` field when it saves, and can say whether an entry will be published before that listener has run.
- `ApplyScheduledPublishing`, the job that publishes and unpublishes entries on their scheduled dates, and its `scheduled_publishing` configuration.

Handles, field names and what the workflow does for each collection are unchanged from the site. The front-end password and private-entry gate (`ProtectEntry`) stays in the site for now; it is decided separately.

## Requirements

- PHP 8.4 or later
- Statamic 6.35 or later

## Installation

```bash
composer require uams-web/aether-publishing
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-publishing-config
```

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
