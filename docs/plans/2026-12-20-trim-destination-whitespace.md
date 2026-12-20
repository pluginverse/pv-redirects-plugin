---
title: "Plan: Trim destination whitespace"
description: "Remove whitespace around redirect destinations at every writer, then validate and store the rest."
status: approved
date: 2026-12-20
size: bounded
specs: ["redirects"]
---

## Intent

1.3.1 stores editor destinations verbatim (ADR-0014). A destination pasted with a leading space,
such as ` /about/`, saves without error but redirects to `https://example.com/ /about/`. 1.3.0
removed the leading space through `esc_url_raw`, so this is a 1.3.1 regression. A trailing line
break pasted from a spreadsheet fails the save as a control character. The manager dialogs trim
in the browser; the sidebar, the REST routes, WP-CLI and QPPR imports do not. The owner ruled for
trimming on save: a better editing experience outweighs verbatim storage for this case.

Success: surrounding whitespace never reaches storage through any writer, and the scheme check
sees the stored value.

## Acceptance criteria

- Editor REST saves store ` /about/`, `/about/ `, `  https://example.com/x  `,
  `services/implants/` followed by a line break, and a tab before `123` without the surrounding
  whitespace. The saved ` /about/` resolves to `home_url('/about/')`.
- `OptionStore::set()`, `PostMetaStore::set()`, the standalone and post-redirect REST routes,
  and QPPR quick and post imports store the same trimmed values.
- ` javascript:alert(1)` and a tab before `javascript:` are rejected by every writer, as
  `javascript:alert(1)` already is.
- Whitespace inside a destination is kept, and control characters inside it are still rejected.
- Existing stored values are not rewritten.
- The manager REST routes and WP-CLI reject an empty or whitespace-only destination.

## Non-goals

- Rewriting destinations saved with surrounding whitespace under 1.3.1.
- Trimming in the sidebar's text field; the server holds the single rule.
- Repair tooling for destinations damaged by `esc_url_raw` before 1.3.1 (separate plan).

## Design

`OptionStore::assertValidDestination()` trims before it checks, so every caller validates what
will be stored. Each writer stores the trimmed value:

- `OptionStore::set()` and `PostMetaStore::set()` (standalone and post-redirect REST routes,
  WP-CLI);
- the `_pv_redirect_to` meta `sanitize_callback` (editor saves and any other
  `update_post_meta()` write, which includes QPPR post imports);
- the Migrator's quick-redirect loop, which trims before its empty check, its comparison with
  existing rows, validation and copy. QPPR post imports trim before their empty check.

Runner-up: trimming while building the map (ADR-0015, option 2). It would also repair values
saved under 1.3.1, but it splits the rule between write and read and needs a second scheme check
on the read side.

Tests: a shared provider of whitespace cases (input and stored value) drives the editor REST
save, both stores, the manager routes and the Migrator. The unsupported-scheme provider gains
whitespace-prefixed schemes, so every existing rejection test covers them.

## Spec delta

- `docs/specs/redirects.md`: MODIFIED destinations are stored as entered without surrounding
  whitespace (was "exactly as entered"); ADDED the trim-then-validate rule and ADR-0015.

## Docs impact

- `CHANGELOG.md`: an Unreleased Fixed line.
- ADR-0014: status superseded by ADR-0015.

## Decisions

- [0015: Trim surrounding whitespace before validating destinations](../decisions/0015-trim-destination-whitespace.md), superseding 0014.

## Tasks

1. **Trim at every writer.** Files: `src/OptionStore.php`, `src/PostMetaStore.php`,
   `src/Admin.php`, `src/Migrator.php`; tests in `tests/AdminTest.php`,
   `tests/OptionStoreTest.php`, `tests/PostMetaStoreTest.php`, `tests/RestControllerTest.php`,
   `tests/MigratorTest.php`. Docs: spec, changelog. Commit:
   `fix(redirects): trim whitespace around destinations`.

## Rulings

- [trim set] PHP `trim()`'s default set, not only spaces — pasted tabs and line breaks are the
  same typo — cost if wrong: low, surrounding tabs are never meaningful in a URL.
- [order] trim before validating — the scheme check must see the stored value — cost if wrong:
  high, ` javascript:` would pass validation and be stored as `javascript:`.
- [blank destinations] the standalone REST routes and WP-CLI `create` reject an empty or
  whitespace-only destination, as the post-redirect route already did — trimming would
  otherwise turn pasted spaces into an empty redirect to the home page (found in review) —
  cost if wrong: low, an API client that saved empty standalone destinations gets HTTP 400.
- [no client trim] the sidebar field keeps what the editor typed until save; the save response
  carries the trimmed value — cost if wrong: low, the field shows the trimmed value after save.

## Deferred

- Destinations saved with surrounding whitespace under 1.3.1 stay until someone saves them
  again; 1.3.1 shipped on 2026-12-20, so few can exist.
