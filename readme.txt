=== PV Redirects ===
Tags: redirects, redirect, wildcard, migration, seo
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.3.2
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Manage fast redirects, wildcards, and per-post redirects, with WP-CLI migration from Quick Page/Post Redirect.

== Description ==

Keep your URLs working with a redirect manager for WordPress. PV Redirects compiles rules into one autoloaded map for the front-end read path, and provides an admin screen, editor sidebar, REST API, and WP-CLI commands.

* Create quick redirects and set redirects on public posts and pages.
* Match wildcard paths and carry matched text into destinations.
* Choose 301, 302, 307, or 308 status codes.
* Control case sensitivity, query-string preservation, and the default status.
* Optionally check once a day whether destinations still work, and see which are broken.
* Preview and migrate supported Quick Page/Post Redirect (QPPR) data with WP-CLI.

[Source code](https://github.com/pluginverse/pv-redirects-plugin) is public. Production admin bundles are included; reproduce them from the source lockfile with `npm ci` followed by `npm run build`.

== Installation ==

1. Upload the plugin ZIP under Plugins > Add New > Upload Plugin, or install it in `wp-content/plugins/`.
2. Activate PV Redirects through the Plugins screen.
3. Open PV Redirects to add redirects and adjust settings.

== Frequently Asked Questions ==

= How do I migrate from Quick Page/Post Redirect? =

With WP-CLI installed, run `wp pv-redirects migrate --dry-run` to preview the migration, then `wp pv-redirects migrate` to copy supported data. Review the warnings and verify your redirects. Deactivate Quick Page/Post Redirect after migration so the two plugins do not compete. Source data remains in place unless you explicitly use `--delete-source`; back up first. Some features, including meta refresh, link rewriting, new-window targets, and nofollow, are not migrated.

= What do wildcards match? =

An asterisk matches characters within a path segment. A trailing `/*` matches the remaining path; a destination asterisk receives the matched text. Exact rules take precedence over wildcard rules.

= Can I redirect an individual post? =

Yes. Use the Redirect panel in the editor for a public post type. By default, managing this panel requires the `manage_options` capability.

= Does the plugin contact other websites? =

Not by default. If you turn on "Check destinations", your server requests the addresses on other websites that your redirects point to, at most 3 requests a day, to see whether they still answer. "Check all" does this sooner, at most 5 requests every 15 minutes. As with any WordPress request, the other website sees your server's address and your site's URL. Destinations on your own site are looked up in the database, and a page that looks missing is confirmed with a request to your own site. Redirects are never changed by these checks.

== Screenshots ==

1. Overview of PV Redirects and its redirect features.
2. Redirect manager for creating and editing quick redirects.
3. Redirect panel in the post editor.
4. Redirect settings.

== Changelog ==

= 1.3.2 =
Fixed:

* Ignore spaces, tabs, and line breaks around a redirect destination on every screen, REST route, WP-CLI command, and QPPR import. Since 1.3.1, a destination pasted with a leading space, such as ` /about/`, saved without error but redirected to a broken address, and a trailing line break failed the save.
* Reject an empty or whitespace-only destination when creating or updating a standalone redirect through the REST API or WP-CLI, as the page redirect route already did, instead of saving a redirect to the home page.

= 1.3.1 =
Fixed:

* Preserve redirect destinations exactly as entered in the block editor and post redirect manager, including paths without a leading slash and numeric post IDs. Invalid editor destinations now fail with HTTP 400 before anything is saved.
* Apply consistent destination scheme validation across redirect writers, including QPPR imports; rejected imports warn and retain their source data for review. Existing stored destinations are never rewritten.

= 1.3.0 =
Added:

* Link redirected pages straight to their destination in menus, page lists, and other permalinks on public pages, saving visitors a request. Off by default; turn it on with the `pv/redirects/rewrite_permalinks` filter.
* Announce redirect and settings changes with the `pv/redirects/changed` action, so cache plugins can clear the pages affected.

Changed:

* Confirm compatibility with WordPress 7.2.

= 1.2.0 =
Added:

* Show existing page- and post-attached redirects (active and inactive) alongside standalone redirects on the PV Redirects admin screen, with source filter tabs (`All`, `Standalone`, `Pages & Posts`) and REST endpoints to edit or remove them without deleting the underlying content; creating new redirects remains standalone-only.

Changed:

* Remove the WP-CLI reference from the empty-state message on the PV Redirects admin screen and label standalone rules as `Standalone` instead of `Option`.

= 1.1.2 =
Fixed:

* Keep a preserved incoming query string ahead of a destination fragment, so a visit to `/create-site/?gclid=x` still sends `gclid` when the target ends in `#contact`.

= 1.1.1 =
Added:

* Warn about HTML-escaped query separators in new redirect sources and offer a guarded correction in the admin.

Fixed:

* Import QPPR source queries with HTML-escaped ampersands so they match normal HTTP requests.

= 1.1.0 =
Added:

* Precompute safe permanent redirect chains across quick and per-post rules to reduce browser hops.
* Explain redirect status choices beside each status selector.

= 1.0.2 =
Fixed:

* Match query strings without regard to case when case-sensitive matching is disabled, including on existing installations.
* Import same-site full URL sources from Quick Page/Post Redirect as site-relative paths, preserving their query strings and warning about conflicting or unsupported sources.

Added:

* Add a release preparation command that synchronizes version metadata and changelogs, and uses the same notes for GitHub releases.

= 1.0.1 =
Fixed:

* Match query strings without regard to case when case-sensitive matching is disabled, including on existing installations.
* Import same-site full URL sources from Quick Page/Post Redirect as site-relative paths, preserving their query strings and warning about conflicting or unsupported sources.

Added:

* Add a release preparation command that synchronizes version metadata and changelogs, and uses the same notes for GitHub releases.

= 1.0.0 =
* Initial release with quick and per-post redirects, wildcards, WP-CLI, and QPPR migration.
