---
title: "Plan: Preserve and validate sidebar destinations"
description: "Save editor destinations without URL rewriting and share scheme validation across redirect writers."
status: done
date: 2026-12-19
size: bounded
specs: ["redirects"]
---

## Intent

The block editor's `esc_url_raw` meta sanitizer turns a relative destination such as
`services/implants/` into `http://services/implants/`. The matcher then treats the first
path segment as a host. Other redirect writers preserve the destination. Make editor saves
follow the same storage contract while retaining protocol safety.

## Acceptance criteria

- A real REST page-meta update stores slashless paths, `/` paths, absolute URLs, and numeric
  post IDs exactly as entered. Slashless paths resolve beneath `home_url`, including its
  subdirectory, and active rules reach the computed map through the existing deferred rebuild.
- Controls and destinations longer than the existing 2048-byte limit return HTTP 400 before
  any post or redirect-meta write. Rejected updates preserve existing destinations.
- Every supported writer rejects schemes outside `wp_allowed_protocols()` without changing
  accepted destinations. Sidebar and standalone/post manager REST routes have regression tests.
- Existing stored single-label HTTP hosts remain unchanged during upgrade and rebuilding.
- Destination help text describes relative paths and numeric post IDs consistently.
- New regression tests fail against 1.3.0 before implementation. Required PHP tests, PHPStan,
  JavaScript lint, and committed builds pass afterward.

## Non-goals

- Repairing or guessing the intent of existing destinations.
- Adding single-label-host notices without the owner's separate approval.
- Bumping versions, tagging, pushing, or releasing. Propose 1.3.1 in the handoff.

## Design

Remove `esc_url_raw` from destination-meta registration. WordPress does not support a
`validate_callback` argument on `register_post_meta`; its allowed-argument filter discards it.
Instead, register a static `rest_{$post_type}_item_schema` filter for each public post type
and attach destination validation to the existing `meta` argument's `validate_callback`.
Keep the core associative-array check and null/reset behavior. Validate destination strings
with `OptionStore::assertValidDestination()` before REST invokes the post controller.

Extend that existing validator with a case-insensitive scheme check against
`wp_allowed_protocols()`, using the same `wp_parse_url` scheme detection as the matcher.
`OptionStore::set`, `PostMetaStore::set`, and both manager REST mutation paths already call
this validator. Keep current controls and byte-length checks; reject rather than sanitize.
The QPPR migrator writes in bulk without store mutators; call the same validator before
planning either kind of new import, warn on rejection, and retain rejected source rows even
with `--delete-source`. Dry runs must make the same validation decisions as real runs.

Output audit: `wp_redirect()` calls `wp_sanitize_redirect()`, which strips unsafe header
characters but does not enforce a scheme allowlist. `PermalinkRewriter` returns a raw URL;
WordPress menu and page walkers escape `href` with `esc_url()`, and other consumers retain
their normal output-escaping responsibility. The React manager links only HTTP(S) URLs and
site paths; other destinations render as escaped text. No output path should normalize
stored destinations. Trusted runtime destination filters retain their existing contract.

The alternatives are a sidebar-only protocol check (leaves inconsistent writer behavior),
HTTP(S)-only validation (needlessly rejects schemes the sidebar previously allowed), or
schema-only limits (cannot reuse the canonical validator or guarantee pre-write rejection).

## Spec delta

- `docs/specs/redirects.md`: document verbatim destination storage, shared protocol validation,
  pre-write REST-meta validation, and preservation of existing values.

## Docs impact

- `CHANGELOG.md`: add a Fixed entry under Unreleased.
- `docs/specs/redirects.md`: link regression tests and the safety decision.

## Decisions

- [0014: Validate destinations without rewriting their value](../decisions/0014-validate-destinations-without-rewriting.md).

## Tasks

1. Add failing REST-meta tests in `tests/AdminTest.php`, with writer-parity tests in the
   existing REST and store test classes. Exercise resolution and unchanged data on failure.
2. Fix meta registration and REST validation in `src/Admin.php`, extend destination
   validation in `src/OptionStore.php`, and update manager REST errors. Cover bulk imports
   in `src/Migrator.php` and `tests/MigratorTest.php` so they cannot bypass the shared rule.
3. Correct destination help text in the sidebar and both manager modals; rebuild `build/`.
4. Update the spec and changelog, run the required checks, review the final diff, and commit
   the complete change as `fix(redirects): preserve and validate editor destinations`.

## Rulings

- [storage] Preserve the existing byte-based 2048 limit rather than changing Unicode length
  semantics as part of this bug fix; cost if wrong: low, matches other writers.
- [protocols] Reuse WordPress's filterable protocol list, preserving allowed non-HTTP schemes
  and explicit single-label hosts; cost if wrong: medium, unsupported schemes require deliberate
  site configuration.
- [test environment] Use `WP_ENV_PORT=18988` and `WP_ENV_TESTS_PORT=18989` because another
  environment owns port 8888; cost if wrong: low, no repository configuration changes.
- [migration] Source inspection found that bulk imports bypass both store mutators. Apply the
  requested writer-wide validation before new imports, without altering existing PV records;
  cost if wrong: low, rejected QPPR rows remain available for review.

## Deferred

- The optional single-label-host notice requires a separate user request and approval.

## Validation

- Before the fix: 84 targeted cases produced 47 failures, including
  `services/implants/` becoming `http://services/implants/`, `123` becoming `http://123`,
  and invalid editor input returning 200 instead of 400. The fixture re-registers meta
  after WordPress's test teardown and resets cached REST schemas between tests.
- Before migration validation: all 10 invalid-destination cases failed because the dry run
  incorrectly counted rejected destinations as imports.
- After the fix: `composer test` passed with 331 tests and 1727 assertions;
  `composer phpstan` reported no errors; `npm run lint` and `npm run build` exited 0.
- The build uses the locked dependency versions; generated bundles and asset manifests are
  included. `git diff --check` passed. Version metadata remains at 1.3.0.
