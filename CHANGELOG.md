# Changelog

Changes to `semitexa/platform-settings` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- A request that was still on its way when its account was deleted could store a personal setting after that, such as a note or a window's place, and nobody removed it. It is removed now. For this the table `platform_settings` notes a deleted account for at least a day, by a check sum and not by its id. There is nothing to set up.
- Deleting an account locked the whole table of settings until it was done: everybody's settings waited to be stored, and accounts deleted at the same time could fail with a deadlock. Only the rows of that account are locked now.
