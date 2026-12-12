One entry per symptom, as you meet it: the message or behavior, its cause, and the fix.

- [No collection is registered](#no-collection-is-registered)
- [A stored schedule is ignored](#a-stored-schedule-is-ignored)
- [A schedule passed and nothing changed](#a-schedule-passed-and-nothing-changed)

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

**Cause:** the scheduler or the queue worker is not running, `scheduled_publishing.schedule.enabled` is `false`, or the collection is not registered.

**Fix:** check each. `php artisan schedule:list` shows whether the job is scheduled.
