---
title: "Redirects"
description: "HTTP redirect matching and execution: storage, the computed map, wildcards, per-post redirects, migration from QPPR, admin, CLI, and REST."
status: current
---

<!-- Living spec: what the feature does NOW. Change it in the same commit as the behavior it describes. Planned behavior belongs in the change's plan (docs/plans/) as a spec delta until it ships. -->

## Intent

PV Redirects moves sites off Quick Page/Post Redirect (QPPR) without downtime: redirects keep
living in an option and in post meta where editors expect them, while the front-end read path
loads exactly one autoloaded, precomputed map per request. For Pluginverse sites it is the single
redirect manager — CLI-first, no jQuery, wildcard-capable.

## Behavior

### Storage

- Quick redirects live in option `pv_redirects`: `request => ['to' => string, 'status' => int]`,
  per-row status 301/302/307/308. Requests may not contain more than 8 `*` (ReDoS bound);
  destinations are rejected with control characters, over 2048 bytes, or an explicit URL
  scheme outside WordPress's `wp_allowed_protocols()` list (case-insensitive).
- Per-post redirects live in post meta `_pv_redirect_to`, `_pv_redirect_status`, `_pv_redirect_active`
  (`'1'`/`''`), registered for REST on all public post types. Writing them requires the filterable
  capability `pv/redirects/post_meta_capability` (default `manage_options`) — see ADR-0006.
- Accepted destinations are stored as entered, without surrounding whitespace, by the sidebar,
  manager REST routes, both stores, CLI, and QPPR imports: absolute URLs, `/` paths, slashless
  relative paths, and numeric post IDs. Every writer trims spaces, tabs, and line breaks around
  the destination, then validates and stores the rest; characters inside it are kept as typed
  (ADR-0015). All use `OptionStore::assertValidDestination()` for the same controls, length,
  and scheme rules, checked on the trimmed value (ADR-0014, ADR-0015). A whitespace-only
  destination counts as empty: the manager REST routes and WP-CLI reject an empty destination
  as missing (HTTP 400 `pv_redirects_invalid_destination` from REST). Editor REST saves reject invalid destinations with
  HTTP 400 from the `meta` argument's `validate_callback`, before writing post fields or
  meta; an invalid update preserves existing data. Empty editor destinations and null meta
  resets remain supported. Upgrades and rebuilds never rewrite canonical destinations,
  including explicit single-label HTTP hosts, whose intent cannot be inferred.
- Settings live in `pv_redirects_settings`: `enabled`, `case_sensitive`, `preserve_qs`,
  `default_status`, `validate_destinations`; filterable via `pv/redirects/settings`.
- Destination check results live in `pv_redirects_validation` (autoload no), written only by the
  checks' cron run and removed on uninstall.
- The computed map `pv_redirects_map` (autoload yes) is the ONLY read-path artifact: exact rules,
  compiled wildcard rules, a post-ID index, and a snapshot of the settings that affect matching
  (not `validate_destinations`). Rebuilt on every write path
  (store mutations immediately; meta-key changes debounced to one rebuild at `shutdown`).
  Deletable and rebuildable at any time (`wp pv-redirects rebuild`).

### Change event

- `pv/redirects/changed` fires after a rebuild is stored, only when a redirect's final destination
  or status, or a setting, differs from the previous map. Every write path rebuilds, so all are
  covered; a write path that rebuilds once fires once.
- Payload: `redirects` lists `request`, `post_id` (null for standalone redirects), `before`, and
  `after` (`{to, status}`, or null when added or removed); `settings` holds changed settings with
  `before` and `after`. `to` is the end of a resolved chain; wildcards are reported by pattern.
- The plugin reports facts only and never decides what to purge (ADR-0013).

### Matching and execution

- Hook `init` priority 1 (before the query, so 404-bound requests still redirect), skipped for
  admin/cron/CLI requests, REST requests (`rest_route` query var or a `/wp-json/` path prefix —
  `REST_REQUEST` is defined too late to check at `init`), when `?action=no-redirect` is present,
  or when `enabled` is false.
- Request path is site-relative (home URL and subdirectory prefix stripped). Cascade: exact key
  including embedded query string → exact path → path with trailing slash toggled → wildcards in
  insertion order → no match.
- Case-insensitive by default for both paths and query strings (keys case-folded at build and match); `case_sensitive` preserves both. Legacy maps remain readable until an admin request rebuilds them.
- On rebuild, unambiguous exact 301 chains through local relative paths are precomputed across quick and post redirects. Query-qualified intermediate paths, wildcard-only matches, non-301 rules, unsafe URLs and cycles stop optimization. Original rule data remains intact; intermediate redirect hooks do not fire for eliminated hops. Older maps remain usable until an admin request or write rebuilds them.
- Wildcards: `*` = run of non-slash characters, a final `/*` = the entire remaining path,
  `*` in the destination is substituted with the matched text. Exact always beats wildcard; first
  wildcard wins; the wildcard pass tolerates a trailing-slash difference like exact keys do;
  `**` is supported only in trailing position.
- Destinations: absolute URLs pass through, `/path` gets the home prefix, numeric values become
  `home/?p=N`, anything else is relative to home. Incoming query string is preserved
  (`preserve_qs`): appended with `?` or merged with `&`, before any `#` fragment, so the
  visitor's query stays in the query string.
- Execution fires `pv/redirects/redirect`, then the `pv/redirects/destination` filter, then
  `wp_redirect()` with the rule's status and exits.
- `redirect_canonical` guard returns our destination when the map matches, so core
  canonicalization cannot preempt us; `template_redirect` fallback redirects by post ID when a
  permalink changed since the last rebuild (permalink drift).

### Permalink rewriting (opt-in)

- Off unless the `pv/redirects/rewrite_permalinks` filter returns true. It is asked once per public
  HTML page, at the end of `template_include`; the admin, REST, admin-ajax, cron, CLI, feeds, and sitemaps
  never reach that hook and keep real permalinks, as do `?action=no-redirect` views.
- When on, `post_link`, `page_link`, `post_type_link`, and `attachment_link` return the URL the
  redirect would send: same cascade, post-ID fallback, resolved chain, query handling, and
  `pv/redirects/destination` filter, for every status. `pv/redirects/redirect` does not fire.
- Left unchanged: permalinks outside this site's home URL, permalink templates and samples
  (`$leavename`, `$sample`), and every link when `enabled` is false. An attachment under a redirected
  post keeps its real link unless the attachment itself redirects.
- The map is read once per site per request and each permalink resolves once, with no added queries.
  `RedirectMap::rebuild()` turns rewriting off for the rest of the request, so map keys always come
  from real permalinks.
- Returned permalinks remain raw URLs for callers to escape at output. WordPress menu and page
  walkers use `esc_url()` on `href`; redirect headers use `wp_sanitize_redirect()` through
  `wp_redirect()`. Header sanitization does not replace the shared write-time scheme check.

### Destination checks (opt-in)

- Off unless the `validate_destinations` setting is on. While off there is no cron event and no
  check, the check-all route returns 409, and REST output carries nothing about checks. The setting is not part of the map, so
  switching it does not fire `pv/redirects/changed`.
- While on, one daily event, `pv_redirects_validate_destinations`, exists. Every map rebuild, and so
  every settings write and activation, makes the event match the setting. Turning the setting off,
  deactivating, and uninstalling remove it. Turning it off keeps the results.
- Checks only report. They never change, disable, or delete a redirect (ADR-0016).
- Each distinct destination of an active rule is checked once, however many rules share it. A changed
  destination is due on the next run. Results for destinations no rule uses are dropped. A run with
  nothing due and nothing to drop writes nothing.
- Limits per daily run: 3 HTTP requests, counting GET fallbacks and requests to this site, and 200
  local lookups. Longest overdue goes first. Destinations judged from their text alone are not limited.
- The wait doubles with every check in a row that gives the same reason. Settled without a
  request: 1 to 30 days when it passes or cannot be checked, 1 to 7 days when broken. Settled by a
  request: 7 to 90 days when it passes or cannot be checked, 1 to 30 days when broken or unclear.
  Checks less than 12 hours apart count once. A destination is due up to 12 hours
  early, because WP-Cron runs late by a varying amount.
- "Check all" (Broken tab, `wp pv-redirects check-all`, `POST /validation/check-all`) records the
  start time and schedules a one-time event, `pv_redirects_check_all_destinations`. Each batch
  makes at most 5 HTTP requests and 200 local lookups, and schedules another 15 minutes later until
  every destination was checked once since the start. Starting it again meanwhile changes nothing. The
  daily run only makes sure that a batch is scheduled meanwhile. Turning the setting off, deactivating, and uninstalling stop it.
- One run works at a time, guarded by the lock option `pv_redirects_validation_lock`, which expires
  after 5 minutes.
- `broken`: text that is not a valid web address; a host without a dot that is not the site's own host (the message suggests the path it
  was probably meant to be); a loop through the site's own rules, followed as a
  visitor would meet them, query string included; HTTP 404 or 410 confirmed by GET;
  no answer in three checks in a row.
- `ok`: a published post or page, the home page, another redirect rule, or any 2xx or 3xx answer.
  Redirects are not followed.
- `unknown`: wildcard text in the destination, files, archives, custom rewrite rules, any path while
  plain permalinks are used, a missing page not yet confirmed by a request, addresses outside this site's path or on another network site, schemes other than HTTP(S), every other HTTP
  status, one or two checks without an answer, and addresses WordPress refuses to contact.
- Local addresses are looked up in the database. Only where WordPress would show a single post or page
  and none is published does one GET to the site itself decide. Until a request is available the
  destination stays due and keeps its earlier result, unless that was a published page.
- External addresses use `wp_safe_remote_head()` with a 5 second timeout; a 4xx other than 429, or a
  501, is confirmed with a GET limited to 1 KB. If the limit runs out part-way, the destination stays
  due.

### Migration (QPPR → PV)

- WP-CLI only: `wp pv-redirects migrate [--dry-run] [--delete-source] [--skip-quick] [--skip-posts]`.
- Copies `quickppr_redirects`, `_pprredirect_*` post meta, and relevant settings into PV stores;
  the source is untouched unless `--delete-source` (which only removes what this run copied or
  verified as migrated). Idempotent: previously migrated keys/posts are counted as
  `skipped_existing`, never duplicated.
- Dropped QPPR features (new-window, nofollow, link rewriting, meta-refresh) are counted and
  warned, never silent: type `meta` and unknown types downgrade to 301 with warnings; same-site HTTP(S) source URLs within the home path become site-relative keys with query bytes preserved. Foreign, invalid, and unsupported URL sources are skipped with a review warning. Conflicting normalized keys are retained in QPPR for review, including with `--delete-source`.
- QPPR quick source queries normalize one layer of HTML-escaped ampersand separators before URL parsing, with a warning. Native PV keys, source paths, other entities, percent escapes, and destinations are unchanged. Re-running migration can add corrected keys while preserving previously imported PV rows.
- New QPPR destinations that fail shared validation are skipped with warnings in both dry runs
  and real imports. Their source rows/meta remain available for review even with `--delete-source`;
  existing PV records remain untouched.
- Report ends by instructing the operator to deactivate QPPR (both plugins at `init:1` would
  double-redirect).
- Migration loads through the production plugin classmap without Composer or development dependencies.

### Admin, CLI, REST

- Status defaults to 301; explicit configured statuses remain unchanged. Status selectors provide guidance on permanent, temporary, and method-preserving redirects.
- Admin page "PV Redirects": unified redirects table with source tabs (`All`, `Standalone`,
  `Pages & Posts` with counts), standalone-only creation via Modal (wildcard-aware warnings),
  modal editing and two-step destructive removal for both standalone rules and existing
  page/post-attached redirects (removing a post redirect clears only its `_pv_redirect_*` meta and
  never deletes the post), and settings panel — built on `@wordpress/components`, zero jQuery.
  Empty-state copy avoids WP-CLI jargon. While destination checks are on, each destination shows its
  result below it, and a `Broken` tab lists the active redirects whose destination is broken, with a `Check all`
  button.
- Editor sidebar panel "Redirect" manages the per-post redirect via REST-registered meta; the
  panel only enqueues for users holding the filterable redirect capability (ADR-0006) and never
  loads outside the post-edit screen. Destination help in the sidebar and both manager modals
  describes paths with or without a leading slash and numeric post IDs.
- CLI (`wp pv-redirects`): `rebuild`, `migrate`, `list --format=…`, `validation --status=… --format=…`
  (check results), `check-all` (both an error while checks are off), `create`, `delete`, `match`, `test`. Non-interactive, JSON/CSV output for automation.
- REST `pv-redirects/v1` (capability `manage_options`): standalone redirects CRUD (`/redirects`),
  unified paged listing with source filtering and counts (`/redirect-entries`), existing
  post-attached redirect read/update/delete (`/post-redirects`, `/post-redirects/{post_id}`;
  no creation route — `PUT` returns `404` when a post has no attached redirect, ADR-0011), and
  settings (`/settings`). While destination checks are on, `/redirect-entries` adds `counts.broken`
  and a `validation` object to each entry (`status`: `ok`, `broken`, `unknown`, or `pending`;
  `message`; `checked_at`; `next_check_at`; null for inactive redirects) and `check_all`
  (`is_running`, `remaining`), and `source=broken` lists only broken ones. `POST
  /validation/check-all` starts a check of everything. Success bodies are `{success, data}`; errors are standard `WP_Error`
  bodies with `pv_redirects_*` codes.
- Collection `PUT /redirects` and `DELETE /redirects` accept the exact request key in JSON data;
  the admin uses these routes so encoded slashes never enter URL paths. Existing item routes
  remain supported. Literal percent escapes, plus signs, query strings, and wildcards in JSON
  keys are preserved (ADR-0008).
- Admin warns about escaped ampersands in source queries and offers an explicit correction; corrected creates reject matching existing rules. CLI create warns and retains the literal key.
- Admin scripts load the dependencies declared by their committed build manifests. The JSX
  runtime fallback remains available on WordPress 6.4/6.5.
- Request globals used for routing are checked as scalar strings and unslashed before parsing;
  URL characters are preserved for matching and query-string handling.

## Acceptance criteria

- Matcher golden cases (exact/QS/case/slash/wildcards/capture substitution/metachar safety) hold
  (`tests/MatcherTest.php`)
- Store mutations rebuild the map with correct exact/wildcard/posts indexes
  (`tests/OptionStoreTest.php`, `tests/RedirectMapTest.php`)
- Migration contract: happy path, type mapping, idempotency, dry-run, delete-source scoping,
  settings mapping, wildcard migration (`tests/MigratorTest.php`)
- REST contract incl. error taxonomy and permissions (`tests/RestControllerTest.php`)
- Editor REST meta preserves destinations, resolves slashless paths under root or subdirectory
  homes, rejects invalid input before writes, and preserves single-label hosts on upgrade
  (`tests/AdminTest.php`). Scheme validation and verbatim storage match both stores, every
  manager mutation route, and QPPR imports, including rejected-source retention
  (`tests/OptionStoreTest.php`, `tests/PostMetaStoreTest.php`, `tests/RestControllerTest.php`,
  `tests/MigratorTest.php`).
- Standalone production class loading and admin manifest dependencies (`tests/ProductionBootstrapTest.php`)
- Change event: one event per real change, with its payload (`tests/RedirectChangeEventTest.php`)
- Permalink rewriting: off by default, matches the redirect's URL, safe during rebuilds
  (`tests/PermalinkRewriterTest.php`)
- Destination checks: off by default, request and lookup limits, back-off, verdicts, storage, and REST
  results (`tests/DestinationValidatorTest.php`), WP-CLI results (`tests/CliTest.php`)
- Read path performs no DB beyond the single map option (enforced by review + phpstan, per
  `docs/decisions/0002`)

## Non-goals

- Browser-side link rewriting, per-redirect rewrite flags, `rel=nofollow`, new-window behavior, and
  meta-refresh redirects — dropped from QPPR by decision, warned during migration.
- Rewriting links stored as text: content, custom menu URLs, block-theme navigation links.
- Per-rule hit analytics.
- Repairing broken destinations automatically, or checking them on save.
- A custom storage table (revisit at tens of thousands of rules; see ADR-0002).

## Constraints

- WordPress 6.4+, PHP 8.2+. Admin bundles load as `wp.*` externals; a JSX-runtime shim covers
  WP 6.4/6.5 where `react-jsx-runtime` is not registered.
- phpstan level 9 clean; `src/` classes final and static; read path stays allocation-light and
  query-free.

## Decisions

- [0002: Single computed autoloaded map for the redirect read path](../decisions/0002-computed-autoloaded-map.md)
- [0003: Migrate by copying into PV storage, source untouched](../decisions/0003-copy-on-migrate.md)
- [0004: Wildcard matching semantics](../decisions/0004-wildcard-semantics.md)
- [0005: Drop QPPR's jQuery-era features](../decisions/0005-drop-jquery-era-features.md)
- [0006: Per-post redirects require an admin capability by default](../decisions/0006-per-post-redirect-capability.md)
- [0008: Send redirect mutation keys in JSON bodies](../decisions/0008-redirect-keys-in-json.md)

- [0010: Precompute safe permanent redirect chains](../decisions/0010-precompute-safe-redirect-chains.md)
- [0011: Manage existing per-post redirects from the PV admin page without adding new ones](../decisions/0011-admin-post-redirect-management.md)
- [0012: Rewrite permalinks to their destination, server-side and opt-in](../decisions/0012-opt-in-permalink-rewriting.md)
- [0013: Announce redirect changes as facts and leave cache clearing to listeners](../decisions/0013-announce-redirect-changes.md)
- [0014: Validate destinations without rewriting their value](../decisions/0014-validate-destinations-without-rewriting.md) (superseded by 0015)
- [0015: Trim surrounding whitespace before validating destinations](../decisions/0015-trim-destination-whitespace.md)
- [0016: Check redirect destinations in an opt-in daily cron that only reports](../decisions/0016-opt-in-destination-validator.md)
