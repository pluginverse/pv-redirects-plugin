---
title: "Plan: opt-in permalink rewriting"
description: "Let a site's public pages link straight to a redirect's destination, behind a filter that is off by default."
status: done
date: 2026-12-16
size: bounded
specs: ["redirects"]
---

## Intent

A link to a redirected page costs the visitor an extra request. WordPress builds most of those links on the server, and the plugin already knows where each one ends up. Success: a site adds one filter, and its menus, page lists, and post loops link straight to the destination. A site that does nothing sees no change.

## Acceptance criteria

- With `pv/redirects/rewrite_permalinks` unset or false, permalinks are unchanged and no permalink filters are registered.
- When it returns true, `get_permalink()` on a public page returns the destination for posts, pages, custom post types, and attachments that redirect, through per-post, standalone, or wildcard rules.
- The rewritten URL equals the URL the redirect would send: rule precedence, resolved chains, query handling, and the `pv/redirects/destination` filter included.
- `pv/redirects/redirect` does not fire for rewritten links.
- Nothing is rewritten when redirects are disabled, when `?action=no-redirect` is present, or when the permalink is on another host.
- Permalink templates and samples (`$leavename`, `$sample`) are unchanged.
- A map rebuild during a rewriting request produces the same keys as any other rebuild.
- A `pv/redirects/destination` callback that calls `get_permalink()` does not recurse.
- Links add no database queries.

## Non-goals

- Rewriting links typed into content, custom menu URLs, block-theme navigation links, or term and author links.
- An admin setting, a per-redirect choice, or migration of QPPR's `_pprredirect_rewritelink`.

## Design

New class `PermalinkRewriter`:

- `start()` runs on `template_include`. That hook fires only for public HTML pages, and after `redirect_canonical`, old-slug, and random-content redirects, which all call `get_permalink()` themselves. It asks the opt-in filter once, then registers `rewrite()` on `post_link`, `page_link`, `post_type_link`, and `attachment_link`. They run last, so they see the finished permalink the map is keyed by.
- `rewrite()` turns the permalink into a request path, runs the same cascade as a live request, and falls back to the post-ID index. Results are cached per permalink for the request. The permalink itself is cached before resolving, which also stops recursion.
- `stop()` removes the filters and clears the caches. `RedirectMap::rebuild()` calls it first.

`RedirectHandler` shares its cascade, bypass check, and a new `destinationUrl()`, which replaces the duplicated resolve-and-append code in `send()` and `canonical()`.

The map is read with one `get_option()` per site and kept for the request: reading it per link would unserialize the whole map each time. It is keyed by blog ID, so `switch_to_blog()` uses the right site's map.

Runner-up: `template_redirect` with a check per request type. It lost because it runs before or alongside core's own redirects and needs a list of exceptions that `template_include` does not.

## Spec delta

- `docs/specs/redirects.md`: ADDED "Permalink rewriting (opt-in)"; MODIFIED the link-rewriting non-goal to cover browser-side and stored links only.

## Docs impact

- `README.md`: feature line, filter reference, `pv/redirects/destination` note, dropped-features list.
- `docs/product/vision.md`: "What it is not" no longer rules out permalinks.
- `CHANGELOG.md`: `[Unreleased]` entry.
- Migration warning: link rewriting is not migrated, but names the filter.

## Decisions

- [0012: Rewrite permalinks to their destination, server-side and opt-in](../decisions/0012-opt-in-permalink-rewriting.md)

## Tasks

1. Commit this plan and ADR-0012.
2. Add `PermalinkRewriter`, its wiring, and the `RedirectHandler` and `RedirectMap` changes, with tests and every doc above, in one commit.

## Rulings

- [status] Rewrite every status, not just 301 — the link is built per page view, so a temporary redirect is still honored while it lasts — cost if wrong: low, one condition.
- [scope] Match standalone and wildcard rules too, not just per-post ones — a standalone rule beats a post's own redirect, so using the post index alone could link somewhere the redirect would not go — cost if wrong: low.
- [rebuild] Stop rewriting for the rest of the request instead of pausing — later links keep their real URL, which still works, and there is no state to restore — cost if wrong: low.
- [priority] Start at the end of `template_include`, not the beginning — a callback that answers the request itself, such as an export, then keeps real links; one that renders a page itself only keeps the hop — cost if wrong: low, one number.
- [attachments] Rebuild an attachment's link from its parent's real permalink before resolving — WordPress extends the parent's link, which is a destination when the parent redirects — cost if wrong: medium, broken links.
- [feeds] Feeds keep real URLs — readers use them to identify entries — cost if wrong: low, one extra hop.

## Deferred

- None.
