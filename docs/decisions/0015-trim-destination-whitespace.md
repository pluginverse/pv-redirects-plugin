---
title: "0015: Trim surrounding whitespace before validating destinations"
description: "Every redirect writer removes whitespace around a destination, then validates and stores the rest unchanged."
status: accepted
date: 2026-12-20
decision-makers: "Spenser Hale (ruling), Claude (drafting)"
supersedes: "0014"
---

## Context

ADR-0014 removed the editor's `esc_url_raw` meta sanitizer and stores accepted destinations
verbatim. `esc_url_raw` also removed leading whitespace, so 1.3.0 saved a pasted ` /about/` as
`/about/`. Since 1.3.1 the block editor stores ` /about/` as typed, and the resolver treats it as
a slashless relative path: visitors go to `https://example.com/ /about/`, which does not exist.
Trailing spaces were already broken in the sidebar before 1.3.1 (`esc_url_raw` encoded them as
`%20`). Since 1.3.1, a trailing line break pasted from a spreadsheet fails the save as a control
character. The manager's dialogs already trim in the browser; the sidebar, the REST routes,
WP-CLI and QPPR imports do not.

Whitespace around a destination is never meaningful: a URL or path cannot start or end with a
literal space, and `wp_sanitize_redirect` would encode one rather than keep it.

Trimming changes what the scheme check sees. `wp_parse_url( ' javascript:alert(1)' )` finds no
scheme, so validating the raw value and then storing the trimmed one would let a disallowed
scheme through.

## Options considered

1. **Trim, then validate and store the trimmed value (chosen)**: fixes pasted values on every
   screen with one rule, and the scheme check sees exactly what is stored. Departs from
   ADR-0014's verbatim rule for surrounding whitespace only.
2. **Store verbatim, trim while building the redirect map**: keeps stored text unchanged and also
   repairs values saved under 1.3.1, but splits the rule between write and read, needs a second
   scheme check at map build, and shows editors a stored value that differs from what visitors
   get.
3. **Reject surrounding whitespace with HTTP 400**: keeps ADR-0014 intact, but turns an
   invisible typo into a failed save the editor has to diagnose.
4. **Leave it**: destinations pasted with a space keep producing broken redirects.

## Decision

We will remove surrounding whitespace (PHP `trim()`'s default set: spaces, tabs, line breaks,
NUL, vertical tab) from destinations at every writer, then validate the trimmed value and store
it, because a small paste error should not break a redirect or a save, and the scheme check must
see the value that is stored.

Everything else ADR-0014 decided stays: characters inside a destination are kept as entered;
control characters inside the value, values over 2048 bytes, and explicit schemes outside
`wp_allowed_protocols()` are rejected; editor REST saves validate from the `meta` argument's
`validate_callback` before writing; QPPR imports validate before copying and retain rejected
sources; existing stored destinations are never rewritten.

Where it applies:

- `OptionStore::assertValidDestination()` validates the trimmed value, so every caller checks
  what will be stored.
- `OptionStore::set()` and `PostMetaStore::set()` store the trimmed value. This covers the
  standalone and post-redirect REST routes and WP-CLI.
- The `_pv_redirect_to` meta `sanitize_callback` trims. This covers editor saves and any other
  `update_post_meta()` write, including QPPR post imports.
- QPPR imports trim before their empty check; quick redirects also trim before comparing with
  existing rows.

## Consequences

- A destination pasted with spaces or a trailing line break works on every screen and through
  every API.
- A stored destination can differ from the submitted text by surrounding whitespace; nothing
  else changes.
- A whitespace-only destination counts as empty: the editor treats it as clearing the redirect,
  the manager REST routes and WP-CLI reject it as missing, and QPPR imports skip it. The
  standalone routes used to accept an empty destination, which redirected to the home page;
  they now reject it like the post-redirect route.
- Destinations saved with surrounding whitespace under 1.3.1 stay as stored until someone saves
  them again; no upgrade rewrites them.
- Re-running a QPPR import compares trimmed source values, so a quick redirect imported with
  surrounding whitespace under 1.3.1 reports that the existing redirect differs.

## Revisit when

A destination needs meaningful leading or trailing whitespace, or the editor gains client-side
normalization that makes the server-side trim redundant.

## Links

- Supersedes: [0014: Validate destinations without rewriting their value](0014-validate-destinations-without-rewriting.md)
- Spec: [Redirects](../specs/redirects.md)
- Plan: [Trim destination whitespace](../plans/2026-12-20-trim-destination-whitespace.md)
