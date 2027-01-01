# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Check once a day whether redirect destinations still work, and show broken ones on the PV Redirects screen, through REST, and with `wp pv-redirects validation`. This also finds destinations without a real domain, such as `http://some-section/some-page/`, and suggests the path that was probably meant. Off by default; turn on **Check destinations** in the settings. Redirects are never changed, and at most 3 web requests are made a day. **Check all** in the Broken tab, or `wp pv-redirects check-all`, checks everything sooner in the background, at most 5 requests every 15 minutes.

## [1.3.2] - 2026-12-20

### Fixed

- Ignore spaces, tabs, and line breaks around a redirect destination on every screen, REST route, WP-CLI command, and QPPR import. Since 1.3.1, a destination pasted with a leading space, such as ` /about/`, saved without error but redirected to a broken address, and a trailing line break failed the save.
- Reject an empty or whitespace-only destination when creating or updating a standalone redirect through the REST API or WP-CLI, as the page redirect route already did, instead of saving a redirect to the home page.

## [1.3.1] - 2026-12-20

### Fixed

- Preserve redirect destinations exactly as entered in the block editor and post redirect manager, including paths without a leading slash and numeric post IDs. Invalid editor destinations now fail with HTTP 400 before anything is saved.
- Apply consistent destination scheme validation across redirect writers, including QPPR imports; rejected imports warn and retain their source data for review. Existing stored destinations are never rewritten.

## [1.3.0] - 2026-12-16

### Added

- Link redirected pages straight to their destination in menus, page lists, and other permalinks on public pages, saving visitors a request. Off by default; turn it on with the `pv/redirects/rewrite_permalinks` filter.
- Announce redirect and settings changes with the `pv/redirects/changed` action, so cache plugins can clear the pages affected.

### Changed

- Confirm compatibility with WordPress 7.2.

## [1.2.0] - 2026-12-08

### Added

- Show existing page- and post-attached redirects (active and inactive) alongside standalone redirects on the PV Redirects admin screen, with source filter tabs (`All`, `Standalone`, `Pages & Posts`) and REST endpoints to edit or remove them without deleting the underlying content; creating new redirects remains standalone-only.

### Changed

- Remove the WP-CLI reference from the empty-state message on the PV Redirects admin screen and label standalone rules as `Standalone` instead of `Option`.

## [1.1.2] - 2026-12-07

### Fixed

- Keep a preserved incoming query string ahead of a destination fragment, so a visit to `/create-site/?gclid=x` still sends `gclid` when the target ends in `#contact`.

## [1.1.1] - 2026-11-08

### Added

- Warn about HTML-escaped query separators in new redirect sources and offer a guarded correction in the admin.

### Fixed

- Import QPPR source queries with HTML-escaped ampersands so they match normal HTTP requests.

## [1.1.0] - 2026-11-07

### Added

- Precompute safe permanent redirect chains across quick and per-post rules to reduce browser hops.
- Explain redirect status choices beside each status selector.

## [1.0.2] - 2026-11-07

### Fixed

- Match query strings without regard to case when case-sensitive matching is disabled, including on existing installations.
- Import same-site full URL sources from Quick Page/Post Redirect as site-relative paths, preserving their query strings and warning about conflicting or unsupported sources.

### Added

- Add a release preparation command that synchronizes version metadata and changelogs, and uses the same notes for GitHub releases.

## [1.0.1] - 2026-11-07

### Fixed

- Match query strings without regard to case when case-sensitive matching is disabled, including on existing installations.
- Import same-site full URL sources from Quick Page/Post Redirect as site-relative paths, preserving their query strings and warning about conflicting or unsupported sources.

### Added

- Add a release preparation command that synchronizes version metadata and changelogs, and uses the same notes for GitHub releases.

## [1.0.0] - 2026-11-06

### Changed

- Correct the brand name to Pluginverse and replace PR monograms with the canonical standalone plug/orbit symbol in listing banners, icons, and overview artwork. The owner requested replacement of the GitHub 1.0.0 release before WordPress.org approval.

### Fixed

- Load the QPPR migrator in standalone plugin installations, load declared admin bundle dependencies, and normalize WordPress request globals before routing.
- Save, rename, and delete redirects through JSON request keys so Apache's encoded-slash handling cannot block admin changes; existing REST item routes remain supported.
- Honor WP-CLI migration flags, including no-write dry runs and skip/delete-source flags; reject duplicate flag aliases before writing.

### Build

- Add reproducible installable ZIPs, matching semantic-tag validation, pinned wp-env, packaged Plugin Check, GitHub release assets, and manually dispatched WordPress.org SVN publishing with environment approval setup.
- Declare Composer PHP requirements and WordPress plugin keywords; document tagged VCS installation and consumer installer configuration.

### Documentation

- Include the full GPL-3.0-or-later license and standardize licensing metadata, replacing the ambiguous custom additional-permission paragraph.
- Add WordPress.org readme, listing banners/icons/overview, real admin/editor screenshots, and ZIP/Composer installation instructions.
- Document release setup, testing, and intentional Plugin Check warnings.

### Added

- Redirect matching through one autoloaded `pv_redirects_map` option: single-round-trip read path, zero DB queries on a cache hit ([ADR-0002](docs/decisions/0002-computed-autoloaded-map.md)).
- Exact matching with query-string-embedded keys, case folding, and trailing-slash tolerance ([ADR-0004](docs/decisions/0004-wildcard-semantics.md)).
- Wildcard redirects with capture substitution (`/old/*` → `/new/*`); ordered, first match wins, exact always beats wildcard.
- Quick redirects storage (`pv_redirects`) and per-post redirect meta (`_pv_redirect_to`, `_pv_redirect_status`, `_pv_redirect_active`) on any public post type.
- Settings (`pv_redirects_settings`): `enabled`, `case_sensitive`, `preserve_qs`, `default_status`.
- Permalink-drift fallback and `redirect_canonical` guard (QPPR parity), plus the `?action=no-redirect` bypass.
- WordPress admin app under the **PV Redirects** menu built with `@wordpress/components` (no jQuery), plus an editor sidebar panel for per-post redirects.
- REST API namespace `pv-redirects/v1` (redirects CRUD, settings); every write route rebuilds the map.
- WP-CLI command set `wp pv-redirects`: `migrate`, `rebuild`, `list`, `create`, `delete`, `match`, `test`.
- One-command, idempotent migration from Quick Page/Post Redirect (QPPR) with `--dry-run` and `--delete-source` (copy-on-migrate, [ADR-0003](docs/decisions/0003-copy-on-migrate.md)).
- Hooks: `pv/redirects/redirect` action and `pv/redirects/destination` filter; plus `pv/redirects/map_rebuilt`, `pv/redirects/settings`, and `pv/redirects/option_store_pre_save` for extending write/build behavior.

### Security

- Per-post redirect meta writes (REST + editor sidebar) now require the filterable capability
  `pv/redirects/post_meta_capability` (default `manage_options`) instead of `edit_post` — Authors
  can no longer publish site-wide redirects from their own posts ([ADR-0006](docs/decisions/0006-per-post-redirect-capability.md)).
- REST/AJAX-served front-end requests are skipped via `rest_route`/`/wp-json/` detection instead
  of the `REST_REQUEST` constant (defined too late at `init` to guard), so admin-created wildcard
  rules can no longer 301 the REST API.
- Redirect requests with more than 8 `*` and destinations with control characters (or >2048
  chars) are rejected at write time (ReDoS bound + junk-data defense).
- Map rebuild triggers now cover first-time meta writes (`added_post_meta`), deletions
  (`deleted_post_meta`), and post status transitions, debounced to one rebuild per request.
- Uninstall cleans options and post meta across all sites on multisite.
