---
title: "0011: Manage existing per-post redirects from the PV admin page without adding new ones"
description: Expose existing post-attached redirects for listing, editing, and removal in the PV Redirects admin and REST API, while keeping redirect creation standalone-only.
status: accepted
date: 2026-12-08
decision-makers: "Spenser Hale (owner), Antigravity (drafting agent)"
---

## Context

The PV Redirects admin page previously queried only `OptionStore::all()` via `GET /pv-redirects/v1/redirects`, so redirects attached to WordPress pages and posts (such as legacy rules migrated from Quick Page/Post Redirect) were invisible on the main admin screen. Users had to open individual pages or posts to discover, update, or remove those redirects.

New redirects do not need to be tied to pages or posts — creating standalone redirects on the PV Redirects admin page is the preferred workflow. The admin view for page/post redirects exists specifically to inspect, update, and remove existing/legacy attached redirects, not to attach redirects to new pages or posts. Spec: [Redirects](../specs/redirects.md), plan: [admin-post-redirect-management](../plans/2026-12-08-admin-post-redirect-management.md).

## Options considered

1. **Keep `/redirects` backward-compatible and add `/redirect-entries` + `/post-redirects/{post_id}` (edit/delete only) (chosen)**:
   - Preserves the exact `GET /pv-redirects/v1/redirects` response shape for existing REST consumers.
   - Adds `GET /pv-redirects/v1/redirect-entries` (`source=all|standalone|post`, paged, with source counts) for the unified admin table and source tabs.
   - Adds `GET /pv-redirects/v1/post-redirects` and `GET/PUT/DELETE /pv-redirects/v1/post-redirects/{post_id}` (no `POST` route; `PUT` returns `404` when a post does not already carry a redirect).
   - Post redirects are addressed by integer `post_id` instead of request path, avoiding collisions with standalone rules that share the same URL path and avoiding `/redirects/(?P<request>.+)` route overlap.
2. **Mutate `GET /pv-redirects/v1/redirects` to mix standalone and post rows into its `redirects` map**:
   - Breaks existing REST clients expecting `{ "/path/": { to, status } }`.
   - Cannot represent both a standalone rule and a post redirect sharing the same permalink path without key collision.
3. **Allow creating new post-attached redirects from the PV admin page**:
   - Encourages tying new redirects to pages/posts when standalone redirects are the preferred model.

## Decision

We will keep `/redirects` unchanged for standalone rules, add `GET /redirect-entries` for unified paged listing with source counts, and add `GET /post-redirects` plus `GET/PUT/DELETE /post-redirects/{post_id}` to read, update, and remove existing post-attached redirects only (option 1). No creation endpoint or admin flow is added for attaching redirects to pages or posts.

## Consequences

- Existing `/pv-redirects/v1/redirects` REST consumers and tests remain unaffected.
- Admins can see all standalone and page/post redirects together (or filtered by source) on the PV Redirects page, edit an attached redirect's destination, status, and active state, or remove the redirect metadata without deleting the underlying page or post.
- Both active and inactive post redirects (for example, inactive redirects preserved during QPPR migration) are visible and manageable.
- Attempting to `PUT` a post that does not already have a redirect returns `404 pv_redirects_not_found`, enforcing edit-only semantics at the API boundary as well as in the UI.
- The existing block editor sidebar panel remains intact for compatibility; deprecating it is a separate decision if desired later.

## Revisit when

Per-post redirects are fully retired or converted into standalone rules via a dedicated migration tool.

## Links

- Spec: [Redirects](../specs/redirects.md)
- Plan: [Manage page and post redirects in PV admin](../plans/2026-12-08-admin-post-redirect-management.md)
