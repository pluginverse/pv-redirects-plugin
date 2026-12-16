---
title: "0012: Rewrite permalinks to their destination, server-side and opt-in"
description: A filter, off by default, lets a site's public pages link straight to a redirect's destination instead of through the redirect.
status: accepted
date: 2026-12-16
decision-makers: "Spenser Hale (request), Claude (draft)"
---

## Context

Menus, page lists, and post loops link to a redirected page's own URL, so every click costs an extra request and SEO crawlers flag internal links that point at redirects. [ADR-0005](0005-drop-jquery-era-features.md) dropped QPPR's link rewriting together with its jQuery, and named "a concrete site need" as the reason to reopen it. That need has appeared: a multisite network moving off QPPR still relies on server-side rewriting of menu and page-list links, and would gain a hop on each of them without it.

QPPR rewrote links in two ways: a browser script that edited rendered links, and PHP filters on the permalink functions. Only the second is reconsidered here.

## Options considered

1. **Server-side permalink filters behind one opt-in filter (chosen)**: WordPress already builds these links through four filters, and the computed map already holds the destinations. No script, no setting, no stored data.
2. **An admin setting**: discoverable, but adds UI, REST, and map-schema surface for a choice a developer makes once per site.
3. **A per-redirect checkbox (QPPR parity)**: keeps an old choice alive forever as new post meta, for a question that has the same answer on every redirect of a site.
4. **Leave it to each site**: every site would have to reimplement the matching cascade and the contexts where rewriting is unsafe.

## Decision

We will rewrite permalinks on public HTML pages when `pv/redirects/rewrite_permalinks` returns true, defaulting to false, because it removes the hop using data the plugin already loads and changes nothing for sites that do not ask for it.

A rewritten link goes exactly where the redirect would have sent the visitor: it uses the same matching cascade, resolved destination, query handling, and `pv/redirects/destination` filter, for every status code.

This narrows ADR-0005 for server-side permalinks only. The rest of ADR-0005 stands: no browser script, no `rel=nofollow`, no new-window behavior, no meta refresh.

## Consequences

- `get_permalink()` returns the destination on an opted-in site's public pages, for every caller including themes and other plugins. Code that stores a permalink while rendering a page would store the destination.
- Rewriting starts at `template_include`, after core's own redirects have run. The admin, editor, REST API, admin-ajax, cron, WP-CLI, feeds, and XML sitemaps keep the page's real URL.
- The map is keyed by real permalinks, so a rebuild must never see rewritten ones. `RedirectMap::rebuild()` switches rewriting off for the rest of that request.
- `pv/redirects/destination` also runs for rewritten links on opted-in sites, so callbacks should compute a URL and not log. `pv/redirects/redirect` still fires only for real redirects.
- Full-page caches hold the destination, so a changed redirect shows up in links only once the cached page expires. The old link would have picked the change up at once. [ADR-0013](0013-announce-redirect-changes.md) adds an event that cache plugins can use to clear those pages.
- Links stored as text still go through the redirect: links typed into content, custom menu URLs, and block-theme navigation links.

## Revisit when

Sites need to choose per redirect or per status, or non-developers need to turn this on themselves.

## Links

- Spec: [Redirects](../specs/redirects.md)
- Plan: [Opt-in permalink rewriting](../plans/2026-12-16-opt-in-permalink-rewriting.md)
