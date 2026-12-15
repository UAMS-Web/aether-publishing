# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template`. It starts with the template's copy of the synced files, which gets no updates until the repository is added to the sync in `UAMS-Web/uams-claude-skills`. It has no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The template is itself a sync target (`UAMS-Web/uams-claude-skills#466`), so "Use this template" copies what its last sync left, and the first sync of the new repository brings those copies up to date. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-05: A template repository skips the wiki currency check (#134)

**Decision.** `publish-wiki.yml` runs `check-wiki-current.mjs` before publishing, except where `github.event.repository.is_template` is true.

**Why.** The template's `docs/wiki/` pages are skeletons that hold placeholder text on purpose, so the check would fail every publish there. A generated repository is not a template, so its copy of the workflow runs the check with no edit. If the field were ever absent from the event, the check would run, which fails the publish and leaves the wiki as it was.

**Rejected.** A condition on the repository name: a rename of the template's name through a generated repository's files could carry the skip into it. Filling in the skeletons so that they pass: the placeholder text is what an add-on replaces. Removing the step from the template's copy: the add-ons would not inherit it.

**Companion.** `UAMS-Web/statamic-addon-template#134`.

## 2026-12-11: The save-time publishing workflow is its own add-on, `aether-publishing` (UAMS-Web/uams-statamic#1995)

**Decision.** This repository holds the save-time publishing workflow (`SyncEntryPublishedStatus`, `ApplyScheduledPublishing` and the `scheduled_publishing` configuration), moved out of the site with handles, field names and behavior unchanged. It started from `UAMS-Web/statamic-addon-template` at `f8a4191`, with no `LICENSE` yet.

**Why.** An add-on's save-time check needs `SyncEntryPublishedStatus` before the site's own listener has run, so the workflow needs a home add-ons can reach.

**Rejected.** A one-method contract in `aether-clinical` with a required host binding, `aether-shared`, and an existing content add-on.

**Companion.** `UAMS-Web/uams-statamic#1995`.

## 2026-12-11: The add-on is MIT licensed, ahead of UAMS legal's decision (#2)

**Decision.** `aether-publishing` is MIT licensed: a `LICENSE` file with the MIT text and `"license": "MIT"` in `composer.json`, the same text and copyright line (`University of Arkansas for Medical Sciences`, 2026) as `UAMS-Web/aether-redirects`. The README's License section names it and links the file, and `tests/Unit/ReadmeTest.php` and `tests/Unit/SubmissionReadinessTest.php` pin both.

**Why.** A public Packagist package needs a declared license, and the sibling add-ons are MIT, so one license covers them all. The file can change if UAMS legal decides otherwise in `UAMS-Web/uams-statamic#261`, which no longer gates this.

**Rejected.** Waiting for UAMS legal before declaring a license: the package cannot be listed without one.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-12: The first release is `v0.1.0`, cut before the entry gate moves in (#16)

**Decision.** The first release is `v0.1.0`, a full release, with the publishing workflow only. The entry access gate (#23) merges after it. The package is on Packagist, submitted 2026-12-11. A Statamic Marketplace listing is not decided.

**Why.** The site's switch to the add-on (`UAMS-Web/uams-statamic#2003`) keeps its own gate. A first release that already carried the gate would give the site two of them.

**Rejected.** Merging the gate first and removing the site's gate in the same switch: it ties two moves into one site change.

**Companion.** `UAMS-Web/aether-publishing#16`.

## 2026-12-13: Published is Statamic's switch, and schedules write it on each localization (#30)

**Decision.** An entry's state is Statamic's Published switch plus `editors_only`. The status field is not read, and no listener enforces the publish permission: Statamic's controllers do. A scheduled publish that publishes an origin publishes its localizations, and a scheduled unpublish takes them down. An origin that is already published leaves them as they are.

**Why.** Statamic stores Published per localization, so the job is the only thing that can carry a schedule to them.

**Rejected.** Scheduling only the origin: localizations would stay live after a scheduled unpublish. A listener that copies every Published change to localizations: it would override a localization taken down by hand.

**Companion.** `UAMS-Web/aether-shared#124`, `UAMS-Web/uams-statamic#2037`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (#44)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, and the README states the same minimum. The repository owner decided it for every repository.

**Why.** `uams-web/patches-statamic-cms` pins an exact 6.43 release, and the version in use is on the 6.43 line or later.

**Rejected.** Keeping `^6.35`: CI tested 6.35.0 as the lowest allowed release, but none between it and the version in use, and no site runs those releases.

## 2026-12-14: Who may publish an entry is Statamic's own answer, for writes and reads (#38)

**Decision.** The listener that puts back a schedule or a lifted restriction, and the rule for who reads a restricted entry, both ask Statamic's `publish` ability for the entry. Another author's entry takes `publish other authors {collection} entries`. A save is judged by the authors the entry had before it.

**Why.** A user who may publish only their own entries could otherwise schedule another author's entry or lift its restriction. Using the policy keeps one answer with the Control Panel, including its allowance for `configure collections`.

**Rejected.** Narrowing only the writes: the gate would let a user read what they may not change the restriction on, and the two would disagree. Judging the authors after the save: naming oneself as author in the same request would pass.
