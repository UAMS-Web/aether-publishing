One entry per symptom, as you meet it: the message or behavior, its cause, and the fix.

- [No collection is registered](#no-collection-is-registered)
- [A stored schedule is ignored](#a-stored-schedule-is-ignored)
- [A schedule passed and nothing changed](#a-schedule-passed-and-nothing-changed)
- [A localization does not follow its origin](#a-localization-does-not-follow-its-origin)

## No collection is registered

The log holds:

```text
No collection is registered for scheduled publishing, so no schedule was applied.
```

**Cause:** no add-on and no host provider registered a collection.

**Fix:** register one, as in [Schedule a collection](Schedule-a-collection.md).

## A stored schedule is ignored

The log holds:

```text
Ignored a stored schedule whose blueprint has no field for it.
```

**Cause:** the entry holds `publish_at` or `unpublish_at`, and its blueprint no longer has that field.

**Fix:** add the field back to the blueprint, or remove the value from the entry.

## A schedule passed and nothing changed

**Cause:** the scheduler or the queue worker is not running, `scheduled_publishing.schedule.enabled` is `false`, the collection is not registered, or the schedule field is not a `date` field. For a publish, the entry's status may also be one the job does not promote: only `draft`, `pending` or an entry with no status.

**Fix:** check each. `php artisan schedule:list` shows whether the job is scheduled.

## A localization does not follow its origin

A localization stays unpublished after its origin is published again, or stays published after its origin is set to `draft`.

**Cause:** the localization stores a `status_and_visibility` of its own, so it no longer reads the origin's. Unpublishing a localization with its own switch stores one, and so did a scheduled unpublish or a manual draft of the origin before v0.2.0.

**Fix:** remove `status_and_visibility` from the localization's data, then save its origin.
