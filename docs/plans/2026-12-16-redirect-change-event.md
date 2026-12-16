---
title: "Plan: redirect change event"
description: "Fire one action that says which redirects and settings changed, so cache plugins can clear the right pages."
status: approved
date: 2026-12-16
size: bounded
specs: ["redirects"]
---

## Intent

When a redirect changes, cached pages keep the old behavior until they expire. Success: a cache plugin or site code listens to one action and learns exactly which redirects changed, whichever way the change was made.

## Acceptance criteria

- Adding, editing, or removing a standalone, wildcard, or per-post redirect fires `pv/redirects/changed` once, with its request, post ID, and before and after state.
- A settings change is reported with before and after values, and unchanged settings are left out.
- A rebuild that changes nothing fires nothing.
- The new map is already stored when the action fires.
- A redirect whose final destination changes because a later hop changed is reported.
- Several meta writes in one editor save fire one event.

## Non-goals

- Deciding what to purge, or supporting specific cache plugins.
- An event per write inside a bulk operation that rebuilds once.

## Design

`RedirectMap::rebuild()` reads the stored map before replacing it, then compares the two. Exact rules are compared by key and wildcard rules by compiled regex. Each rule is reduced to its final destination and status, so bookkeeping differences do not count as changes.

The payload:

- `redirects`: a list of `request`, `post_id` (null for standalone redirects), `before`, and `after`. The last two are `{to, status}`, or null when added or removed.
- `settings`: changed settings only, each with `before` and `after`.

The map keeps only a wildcard's regex. WP-CLI already turns it back into the pattern for display, so that helper moves to `Matcher` and both use it.

Runner-up: fire from each store mutation. It lost because there are many write paths, and a store does not know about chains or about the map it has not rebuilt yet.

## Spec delta

- `docs/specs/redirects.md`: ADDED "Change event" under Storage.

## Docs impact

- `README.md`: action reference with a cache example; the page-cache note on permalink rewriting links to it.
- `CHANGELOG.md`: `[Unreleased]` entry.

## Decisions

- [0013: Announce redirect changes as facts and leave cache clearing to listeners](../decisions/0013-announce-redirect-changes.md)

## Tasks

1. Commit this plan and ADR-0013.
2. Add the event, its tests, and the docs above in one commit.

## Rulings

- [post_id] When a standalone redirect replaces a post's own redirect on the same path, report the post ID — the listener can still find the pages that link to it — cost if wrong: low.
- [request] Report the request as the matcher stores it, lowercased unless matching is case-sensitive — that is the only form the map has — cost if wrong: low, a cached page under a mixed-case URL stays until it expires.

## Deferred

- None.
