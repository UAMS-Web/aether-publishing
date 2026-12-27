Some collections need entries to go live, or come down, at a time an editor chooses.

## Steps

1. Register the collection's handle from a service provider's `register()` method. An add-on that owns the collection registers it itself; a host registers any collection no add-on owns.

   ```php
   $this->app->make(\UAMSWeb\Aether\Publishing\ScheduledPublishingCollections::class)->register('pages');
   ```

2. Add `publish_at`, `unpublish_at`, or both to the collection's blueprint as `date` fields with time enabled.
3. Keep the collection undated, or without a `date_behavior` that holds entries back.
4. To hold an entry back until `publish_at`, turn its Published switch off.
5. Set the times and save. Only a user who [may publish the entry](Reference.md#permissions) can set or change them. Another user's change is put back, except that clearing `publish_at` is kept.

From the release after v0.5.1, the entry listing's **Schedule** column says when each entry goes live or comes down. See [Reference](Reference.md#the-schedule-column).

## What happens when a time passes

- A due `publish_at` publishes an unpublished entry.
- A due `unpublish_at` unpublishes a published one.
- When both are due, the later one wins. At the same instant, the unpublish wins.
- A scheduled publish or unpublish reaches the origin's localizations. A publish that finds the origin already published leaves them as they are.
- Each time is removed from the entry once applied, so a schedule acts once.

## Reference

- [Reference](Reference.md): the fields, settings, permissions and log messages this guide used.
