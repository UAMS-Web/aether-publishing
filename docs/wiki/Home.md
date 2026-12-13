Aether Publishing is a Statamic add-on that holds the publishing workflow and the entry access gate for UAMS sites. When an entry saves, it keeps the entry's published state in step with the `status_and_visibility` field, and it publishes and unpublishes entries on their scheduled dates. On the front end, it keeps `private` entries from visitors, asks for the password of a password-protected one, and enforces the restrictions by user, role and group that another package supplies.

This wiki holds the documentation: a walkthrough, a task guide, the reference, and troubleshooting. The [README](https://github.com/UAMS-Web/aether-publishing#readme) keeps an overview, the requirements and installation.

## Getting started

- [Installation (README)](https://github.com/UAMS-Web/aether-publishing#installation): add the package to a Statamic install.
- [Walkthrough](Walkthrough.md): a first scheduled publish, from a new install to a published entry.

## Guides

- [Schedule a collection](Schedule-a-collection.md): make one collection's entries publish and unpublish on a schedule.

## Troubleshooting

- [Troubleshooting](Troubleshooting.md): one entry per symptom, with its cause and fix.

## Reference

- [Reference](Reference.md): statuses, fields, settings, the access gate, permissions and log messages.

## Project

- [Project](Project.md): where the add-on is developed and how to report a problem.
