---
title: "Plan: manage page and post redirects in PV admin"
description: "List, edit, and delete existing page/post-attached redirects on the PV Redirects admin page, keep creation standalone-only, and remove WP-CLI copy from the empty state."
status: in-progress
date: 2026-12-08
size: bounded
specs: ["redirects"]
---

## Intent

The PV Redirects admin page currently only lists standalone redirects stored in `pv_redirects`, leaving redirects attached to pages or posts (including legacy redirects migrated from QPPR) invisible on the main admin screen. In addition, the empty-state text mentions WP-CLI, which confuses typical WordPress users.

Success looks like:
- Admins see both standalone redirects and redirects attached to pages/posts on the PV Redirects admin page, with tabs to view `All`, `Standalone`, or `Pages & Posts`.
- Admins can edit (destination, status, active toggle) and delete (remove redirect metadata without deleting the content) existing page/post-attached redirects directly from the PV Redirects admin page.
- Creating new redirects remains standalone-only — there is no UI or REST endpoint to attach a new redirect to a page or post from the PV admin page.
- The empty-state copy no longer mentions WP-CLI.

## Acceptance criteria

- `PostMetaStore::allRedirectPosts()` returns all public-post-type posts (active and inactive, excluding trash/auto-draft) carrying a non-empty `_pv_redirect_to`, primed without N+1 meta queries.
- `PostMetaStore::findRedirectPost()` finds a manageable post with an existing redirect and returns `null` for missing posts, revisions, trashed posts, non-public post types, or posts without `_pv_redirect_to`.
- `GET /pv-redirects/v1/redirect-entries` supports `source=all|standalone|post`, `page`, and `per_page`, returning paged entries plus exact `counts` (`all`, `standalone`, `post`).
- `GET /pv-redirects/v1/post-redirects` lists paged post-attached redirects with `post_id`, `request`, `to`, `status`, `active`, `post_title`, `post_type`, `post_type_label`, `post_status`, `post_status_label`, and raw `edit_url`.
- `GET/PUT/DELETE /pv-redirects/v1/post-redirects/{post_id}` read, update, and delete existing post-attached redirects, rebuild `pv_redirects_map`, validate status/destination, require `manage_options`, and return `404 pv_redirects_not_found` when a post does not already carry a redirect (and no `POST` route exists).
- Deleting a post redirect removes only `_pv_redirect_*` meta keys and never deletes the WordPress post/page.
- Existing `/pv-redirects/v1/redirects` routes remain backward-compatible.
- The PV Redirects admin table displays standalone and page/post redirects with clear source labels, edit/delete actions, a dedicated edit modal for page/post redirects, a reassuring two-step remove confirmation, standalone-only `Add Redirect`, and no WP-CLI text in the empty state.
- `composer test`, `composer phpstan`, `npm run lint`, and `npm run build` all pass cleanly.

## Non-goals

- Attaching a new redirect to a page or post from the PV Redirects admin page.
- Removing or changing the block editor sidebar panel (`admin-src/sidebar.js`).
- Converting post redirects into standalone rules in bulk.

## Design

1. **Store (`src/PostMetaStore.php`, `src/RedirectMap.php`)**:
   - Extract `RedirectMap::permalinkPath( string $permalink ): string` so `RedirectMap::permalinkKey()` and `RestController` share identical home-path stripping while keeping display paths in their original case.
   - Add `PostMetaStore::allRedirectPosts()` querying `WP_Query` for `WP_Post` objects (`update_post_meta_cache => true`, `update_post_term_cache => false`) on public post types with `post_status => ['any', 'inherit']` and non-empty `_pv_redirect_to`.
   - Add `PostMetaStore::findRedirectPost( int $post_id ): ?WP_Post` for strict existence + redirect-presence checks.
   - Enforce `OptionStore::assertValidDestination( $to )` in `PostMetaStore::set()`.

2. **REST API (`src/RestController.php`)**:
   - Preserve `/redirects` and `/redirects/(?P<request>.+)` unchanged.
   - Add `GET /redirect-entries` (`source` in `all|standalone|post`, `page`, `per_page`) returning `{ entries, total, counts: { all, standalone, post }, page, per_page }`.
   - Add `GET /post-redirects` (`page`, `per_page`) and `GET/PUT/DELETE /post-redirects/(?P<post_id>\d+)`.
   - Reject empty or invalid destinations (`pv_redirects_invalid_destination`, 400), invalid statuses (`pv_redirects_invalid_status`, 400), and missing posts or posts without an attached redirect (`pv_redirects_not_found`, 404). No `POST` route on `/post-redirects`.

3. **Admin UI (`admin-src/`)**:
   - Update `admin-src/api.js` with `listRedirectEntries( source, page )`, `updatePostRedirect( postId, to, status, active )`, and `deletePostRedirect( postId )`.
   - Add `admin-src/components/post-redirect-form-modal.js` using `@wordpress/components` (`Modal`, `Notice`, `ToggleControl`, `TextControl`, `SelectControl`, `Button`) to edit an existing page/post redirect (read-only attached content info and path, editable active toggle, destination, and status).
   - Update `admin-src/components/redirects-manager.js` to use `TabPanel` (`All`, `Standalone`, `Pages & Posts` with counts), render meaningful `Source` cells (`Standalone` vs `<Post Type>: <Title>` with edit link and `Inactive`/unpublished status indicators), dispatch Edit/Delete by row source (`Remove redirect` confirmation on post rows so users know content is untouched), keep `Add Redirect` standalone-only, and remove WP-CLI wording from the empty state.
   - Rebuild `build/index.js` and `build/index.asset.php`.

Runner-up considered: modifying `GET /redirects` to mix standalone and post redirects into the `redirects` map. Rejected because it breaks existing REST clients and fails when a standalone rule and a post redirect share the same path.

## Spec delta

- `docs/specs/redirects.md`: MODIFIED Admin, CLI, REST section to document unified listing and edit/delete management of existing page/post redirects in the PV Redirects admin page and the `/redirect-entries` and `/post-redirects` REST routes; ADDED ADR-0011 reference.

## Docs impact

- `docs/specs/redirects.md`: Update admin and REST behavior and add ADR-0011 link.
- `CHANGELOG.md`: Add `[Unreleased]` entries for admin post-redirect management and removing WP-CLI empty-state text.
- `README.md`: Note that existing per-post redirects can also be viewed, edited, and removed from the PV Redirects admin screen.

## Decisions

- [0011: Manage existing per-post redirects from the PV admin page without adding new ones](../decisions/0011-admin-post-redirect-management.md)

## Tasks

1. Commit plan and ADR-0011.
2. Implement `RedirectMap::permalinkPath()`, `PostMetaStore` helpers, and `RestController` endpoints (`/redirect-entries`, `/post-redirects`, `/post-redirects/{post_id}`).
3. Implement `api.js`, `post-redirect-form-modal.js`, and `redirects-manager.js`; run `npm run lint` and `npm run build`.
4. Add unit/integration tests in `tests/PostMetaStoreTest.php` and `tests/RestControllerTest.php`; run `composer phpstan` and `composer test`.
5. Update `docs/specs/redirects.md`, `CHANGELOG.md`, `README.md`, and plan status, then commit.

## Rulings

- [admin-ui] Show both active and inactive post redirects in the admin page — QPPR migration explicitly preserves inactive redirects and editors can toggle them off, so hiding inactive ones would hide legacy data users need to clean up — cost if wrong: low, easy to adjust filter.
- [admin-ui] Replace hardcoded `Option` label in the `Source` column with `Standalone` — plain WordPress language matches removing WP-CLI jargon — cost if wrong: low, UI string only.
- [admin-ui] Use `Remove redirect` as the destructive confirmation label for post rows and clarify in the notice that the content itself was not deleted — prevents editors from fearing that deleting a row deletes the WordPress page/post — cost if wrong: low, UI string only.

## Deferred

- Bulk conversion from post-attached redirects to standalone rules (out of scope for this change).
