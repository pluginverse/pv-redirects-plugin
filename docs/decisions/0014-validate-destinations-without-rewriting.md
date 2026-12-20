---
title: "0014: Validate destinations without rewriting their value"
description: "All redirect writers preserve accepted destination text and share WordPress protocol validation."
status: superseded
superseded-by: "0015"
date: 2026-12-19
decision-makers: "Spenser Hale (request), Codex (implementation)"
---

## Context

The editor sidebar's `esc_url_raw` meta sanitizer prepends `http://` to slashless relative
destinations and numeric post IDs. Other redirect writers preserve these values. Removing
the sanitizer also removes its protocol check. Redirect headers are cleaned by
`wp_sanitize_redirect`, which does not reject unsafe protocols, and opt-in permalink rewriting
returns destination URLs for callers to escape. Destination safety belongs at a shared write
boundary, independently of output escaping.

## Options considered

1. **Preserve text and share `wp_allowed_protocols()` validation (chosen)**: keeps relative
   paths and IDs intact while retaining the sidebar's existing supported schemes.
2. **Allow HTTP(S) only**: simpler, but rejects schemes such as `mailto` and `tel` that the
   sidebar previously accepted through WordPress's protocol list.
3. **Remove the sanitizer without a shared scheme rule**: fixes path corruption but allows
   `javascript:` and `data:` destinations through every writer.
4. **Keep protocol validation only in the sidebar**: leaves different rules across screens.

## Decision

Preserve accepted destination strings verbatim. `OptionStore::assertValidDestination` rejects
control characters, values beyond its existing 2048-byte limit, and explicit schemes outside
WordPress's `wp_allowed_protocols()` list, compared case-insensitively. Both stores and both
manager REST paths use this validator; editor REST saves use it from the `meta` argument's
`validate_callback`, before the controller writes. Scheme detection matches
`Matcher::resolveDestination` through `wp_parse_url`.
Bulk QPPR imports use the same validator before copying new destinations, report rejected
rows, and retain their QPPR source even when `--delete-source` is requested. Dry runs and real
imports use the same checks. Existing PV records remain untouched.

WordPress ignores `validate_callback` in `register_post_meta` arguments, so an item-schema
filter installs the callback on REST's actual `meta` argument. Empty destinations and null
meta resets retain their existing editor behavior. Existing authorization and output escaping
remain in place.

## Consequences

- Slashless relative paths and numeric IDs behave consistently across editing screens.
- Unsupported schemes fail explicitly instead of being stored, stripped, or silently changed.
- WordPress's trusted `kses_allowed_protocols` filter remains the protocol-extension mechanism.
- Existing canonical values are not rewritten during upgrade or map rebuilding: a single-label
  host may be intentional and cannot safely be inferred to be a damaged relative path.
- Output contexts still escape URLs and text appropriately; trusted destination filters remain
  responsible for their returned values.

## Revisit when

A supported scheme needs a different policy from WordPress's allowlist, or WordPress adds a
native pre-write validator for registered REST meta.

## Links

- Spec: [Redirects](../specs/redirects.md)
- Plan: [Preserve and validate sidebar destinations](../plans/2026-12-19-sidebar-destination-validation.md)
- Core: [register_meta](https://developer.wordpress.org/reference/functions/register_meta/)
- Core: [wp_sanitize_redirect](https://developer.wordpress.org/reference/functions/wp_sanitize_redirect/)
- Core: [wp_allowed_protocols](https://developer.wordpress.org/reference/functions/wp_allowed_protocols/)
