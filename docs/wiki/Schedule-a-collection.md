Some collections need entries to go live, or come down, at a time an editor chooses.

## Steps

1. Register the collection's handle from a service provider's `register()` method. An add-on that owns the collection registers it itself; a host registers any collection no add-on owns.

   ```php
   $this->app->make(\UAMSWeb\Aether\Publishing\ScheduledPublishingCollections::class)->register('pages');
   ```

2. Add `publish_at`, `unpublish_at`, or both to the collection's blueprint as `date` fields with time enabled.
3. Keep the collection undated, or without a `date_behavior` that holds entries back. The job is what holds a scheduled entry back.
4. Set the times on an entry and save it. Only a user who may publish the collection can set or change them; another user's change is put back.

## What happens when a time passes

- A due `publish_at` publishes an entry whose status is `draft` or `pending`.
- A due `unpublish_at` unpublishes a published entry and sets its status to `draft`.
- When both are due, the later one wins. At the same instant, the unpublish wins.
- Localizations follow the origin.
- Each time is removed from the entry once applied, so a schedule acts once.

## Reference

- [Reference](Reference.md): the statuses, fields, settings, permissions and log messages this guide used.
