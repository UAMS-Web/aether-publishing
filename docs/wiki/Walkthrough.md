By the end of this page a draft entry publishes itself at a time set on the entry.

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-publishing#installation)), that the host runs Laravel's scheduler, and that a collection (here `pages`) has a blueprint with a `status_and_visibility` field.

## 1. Register the collection

Add the registration to the `register()` method of a service provider in the host:

```php
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;

$this->app->make(ScheduledPublishingCollections::class)->register('pages');
```

Nothing changes yet. A collection that is not registered is never scheduled.

## 2. Add the schedule fields

Add a `date` field with the handle `publish_at` to the collection's blueprint, with its time enabled. Add `unpublish_at` the same way if entries should also come down on a schedule.

## 3. Schedule a draft

In the Control Panel, set an entry's status to `draft`, set `publish_at` to a few minutes from now, and save. The entry stays unpublished.

## 4. Run the scheduler

The job runs every fifteen minutes by default. After the `publish_at` time has passed, the next run sets the entry's status to `published`, publishes it, and removes `publish_at`. The log holds `Applied a scheduled publish.`

**Note:** the job is queued. With a queue other than `sync`, a queue worker has to be running.

## Go further

- [Schedule a collection](Schedule-a-collection.md): unpublishing, localizations and permissions.
- [Reference](Reference.md): every status, field and setting.
