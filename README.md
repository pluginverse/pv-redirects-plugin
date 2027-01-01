## PV Redirects

PV Redirects (Pluginverse Redirects) is a WordPress redirect manager built for speed and automation: every redirect resolves through one autoloaded map, so the front-end read path is a single `get_option` round-trip with zero DB queries on a cache hit. It is a modern replacement for Quick Page/Post Redirect (QPPR) — wildcard redirects, a WP-components admin (no jQuery), and WP-CLI management including one-command migration off QPPR.

## Features

- **Single-round-trip matching**: all redirects compile into the autoloaded `pv_redirects_map` option (exact, query-string, trailing-slash, and wildcard rules); the matchers never hit the database.
- **Quick redirects**: the `pv_redirects` option, request → destination + status, managed via CLI, REST, or the admin.
- **Per-post redirects**: `_pv_redirect_to`, `_pv_redirect_status`, `_pv_redirect_active` on any public post type; the redirect follows the post's permalink, with a permalink-drift fallback between rebuilds.
- **Wildcards**: `*` matches a run of non-slash characters, trailing `/*` matches the entire remaining path, and a destination `*` is replaced with the matched text (`/old/*` → `/new/*`). Exact always beats wildcard.
- **Status codes 301 / 302 / 307 / 308** per redirect, plus the `?action=no-redirect` bypass (QPPR parity).
- **Settings**: enabled (kill switch), case-sensitive matching, query-string preservation, default status.
- **Permalink rewriting** (opt-in, off by default): public pages link straight to the destination instead of through the redirect. Turn it on with the [`pv/redirects/rewrite_permalinks`](#pvredirectsrewrite_permalinks) filter.
- **Destination checks** (opt-in, off by default): a daily job reports redirects that lead nowhere. See [Destination checks](#destination-checks).
- **WP-components admin**: redirects table + settings under the **PV Redirects** menu, and an editor sidebar panel for per-post redirects. No jQuery anywhere.
- **REST API** (`pv-redirects/v1`) backing the admin app; every write rebuilds the map.
- **WP-CLI**: `list`, `validation`, `check-all`, `create`, `delete`, `match`, `test`, `rebuild`, `migrate` — agent-friendly with `--format=json|csv|table` and dry runs.
- **QPPR migration**: one idempotent command, with `--dry-run` and `--delete-source`.

Requires PHP 8.2+ and WordPress 6.4+.

<!-- GETTING STARTED -->

## Getting Started

### Installation

Download the plugin ZIP asset from a [GitHub release](https://github.com/pluginverse/pv-redirects-plugin/releases), then upload it under **Plugins → Add New → Upload Plugin** and activate it. Releases and the first version tag will be available after publication.

For Composer-managed sites, add the Git repository as a VCS source in the **consumer project's** `composer.json`. This example places PV Redirects in `wp-content/plugins/pv-redirects/` and explicitly permits the installer plugin:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/pluginverse/pv-redirects-plugin.git" }
  ],
  "require": {
    "composer/installers": "^2.0",
    "spenserhale/pv-redirects-plugin": "^1.0"
  },
  "config": {
    "allow-plugins": { "composer/installers": true }
  },
  "extra": {
    "installer-paths": { "wp-content/plugins/pv-redirects/": ["spenserhale/pv-redirects-plugin"] }
  }
}
```

Run `composer install` after the `v1.0.0` tag is published. Adjust the installer path to match your site. This VCS setup does not require Packagist registration.

### Source and builds

The [public source repository](https://github.com/pluginverse/pv-redirects-plugin) includes committed production admin bundles. To reproduce them from the lockfile, run `npm ci` followed by `npm run build`. See the [release guide](docs/guides/releasing.md) for packaging and verification.

#### Configuration

Settings live in the **PV Redirects** admin screen and the REST API (`GET/POST /pv-redirects/v1/settings`):

| Setting | Default | What it does |
|---|---|---|
| `enabled` | `true` | Kill switch — `false` disables every redirect |
| `case_sensitive` | `false` | Case-folds incoming requests and rule keys when off |
| `preserve_qs` | `true` | Carries the incoming query string onto the destination |
| `default_status` | `301` | Status used when a rule does not specify one |
| `validate_destinations` | `false` | Runs the daily [destination checks](#destination-checks) |

Quick redirects are managed via the admin table, `wp pv-redirects`, or the REST API. Existing per-post redirects can also be viewed, edited, or removed from the **PV Redirects** admin screen (creating new redirects there remains standalone-only), or managed from the editor sidebar panel (**Redirect** in any public post type).

#### Destination checks

Turn on **Check destinations** in the settings, or from the command line:

```sh
wp eval '\PV\Redirects\Settings::update( [ "validate_destinations" => true ] );'
```

A daily cron event then looks for destinations that no longer work. Results appear under each destination in the admin table, in its **Broken** tab, and in [`wp pv-redirects validation`](#wp-pv-redirects-validation). Redirects are never changed.

- **On this site:** looked up in the database, at most 200 a day. A page that looks missing is confirmed with one request to your own site.
- **On other sites:** any 2xx or 3xx answer passes.
- **Few requests:** at most 3 HTTP requests a day, so a long list takes weeks to get through once.
- **Check all:** the button in the **Broken** tab, or [`wp pv-redirects check-all`](#wp-pv-redirects-check-all), checks everything again in the background, at most 5 requests every 15 minutes.
- **Less and less often:** each time a destination passes, the wait doubles, up to 30 days when a database lookup was enough and 90 days when it took a request. Edit a destination and it is checked on the next run.
- **Broken or not confirmed:** a timeout, a refusal, or a server error is not proof that a page is gone. Such destinations, files, archives, and wildcards show as not confirmed.

If you set the flag with the `pv/redirects/settings` filter instead, run `wp pv-redirects rebuild` once to add or remove the cron event.

## CLI Reference

All commands are idempotent where sensible, print stable output (`--format=json|csv|table` on listings), and dry-run before destructive work.

#### wp pv-redirects migrate

Migrate Quick Page/Post Redirect (QPPR) data. Copy-on-migrate: source data is untouched unless `--delete-source`. Re-running skips already-migrated keys/posts and reports the counts. Always rebuilds the redirect map at the end (except with `--dry-run`).

   ```sh
   # Preview what would be written; writes nothing.
   wp pv-redirects migrate --dry-run

   # Migrate everything, leaving QPPR data in place.
   wp pv-redirects migrate

   # Migrate and drop the QPPR source data afterwards.
   wp pv-redirects migrate --delete-source

   # Only per-post redirects.
   wp pv-redirects migrate --skip-quick
   ```

Flags: `--dry-run`, `--delete-source`, `--skip-quick`, `--skip-posts`. Dropped QPPR features (new-window, nofollow, `meta` redirect types, link rewriting) are counted and reported as warnings — never migrated silently.

#### wp pv-redirects rebuild

Recompute `pv_redirects_map` from the current settings, quick redirects, and post meta.

   ```sh
   wp pv-redirects rebuild
   ```

#### wp pv-redirects list

List quick redirects.

   ```sh
   wp pv-redirects list --format=json
   ```

#### wp pv-redirects validation

Show what the opt-in [destination checks](#destination-checks) found. `--status` accepts `ok`, `broken`, `unknown`, or `pending`.

   ```sh
   wp pv-redirects validation --status=broken --format=json
   ```

#### wp pv-redirects check-all

Check every destination again without waiting for the daily checks. Runs in the background through WP-Cron, at most 5 HTTP requests every 15 minutes, until everything is checked. Running it again meanwhile only reports how many are left.

   ```sh
   wp pv-redirects check-all
   ```

#### wp pv-redirects create

Add a quick redirect. `--status` accepts 301 (default), 302, 307, or 308. Creating an existing request key updates it in place.

   ```sh
   wp pv-redirects create /old-page/ /new-page/
   wp pv-redirects create /2019/press/ https://ext.example/pr --status=302
   ```

#### wp pv-redirects delete

Remove a quick redirect by request key. Idempotent: deleting an unknown key exits cleanly.

   ```sh
   wp pv-redirects delete /old-page/
   ```

#### wp pv-redirects match

Show what the matcher would do for a path: the matched rule and the resolved destination.

   ```sh
   wp pv-redirects match /old-blog/post-1/
   ```

#### wp pv-redirects test

Full request simulation: normalize → match → destination resolution, including query-string handling.

   ```sh
   wp pv-redirects test https://example.com/old-blog/post-1/?utm_source=news
   ```

## Hooks

### Actions

#### pv/redirects/redirect

Fires immediately before the redirect executes (`wp_redirect()` + `exit`). Use it to log, rate-limit, or forward redirect events.

Example
```php
add_action('pv/redirects/redirect', static function(string $request, array $rule) {
    error_log(sprintf('pv-redirects: %s -> %s (%d)', $request, $rule['to'], $rule['status']));
}, 10, 2);
```

#### pv/redirects/changed

Fires once the new redirects are live, whichever way they were changed: admin screen, editor panel, REST, or WP-CLI. It doesn't fire when nothing changed. Use it to clear cached pages.

```php
$changes = [
    'redirects' => [
        [
            'request' => '/old-page/',                             // a wildcard shows its pattern: '/old/*'
            'post_id' => 123,                                      // null for a standalone redirect
            'before'  => [ 'to' => '/first/', 'status' => 301 ],   // null when added
            'after'   => [ 'to' => '/second/', 'status' => 301 ],  // null when removed
        ],
    ],
    'settings' => [
        'enabled' => [ 'before' => true, 'after' => false ],       // only settings that changed
    ],
];
```

- **`to`** is the final destination, so a redirect is also listed when a later hop in its chain changes.
- **`request`** is lowercase unless matching is case-sensitive. The redirect also answers with the trailing slash added or removed, so clear both forms.

Example, where `my_cache_clear_url()` and `my_cache_clear_site()` stand in for your cache plugin's functions:
```php
add_action('pv/redirects/changed', static function(array $changes) {
    $requests = array_column($changes['redirects'], 'request');

    // A setting or a wildcard can affect any page.
    if ($changes['settings'] !== [] || str_contains(implode($requests), '*')) {
        my_cache_clear_site();
        return;
    }

    foreach ($requests as $request) {
        my_cache_clear_url(home_url(trailingslashit($request)));
        my_cache_clear_url(home_url(untrailingslashit($request)));
    }
});
```

With `pv/redirects/rewrite_permalinks` on, pages that link to a redirected post hold its destination too. Use `post_id` to find those pages, or clear the whole site. A standalone redirect has no `post_id`, but `url_to_postid(home_url($request))` returns the post at that path if there is one.

### Filters

#### pv/redirects/destination

Last-chance filter on the resolved destination URL, right before execution. With `pv/redirects/rewrite_permalinks` on, it also runs for each rewritten link, so compute a URL here and leave logging to `pv/redirects/redirect`.

Example
```php
add_filter('pv/redirects/destination', static function(string $destination, array $rule, string $request) {
    // Force https on one legacy host.
    return str_replace('http://legacy.example.com', 'https://legacy.example.com', $destination);
}, 10, 3);
```

#### pv/redirects/rewrite_permalinks

Return `true` to link redirected pages straight to their destination, which saves visitors a request. Off by default.

Example
```php
add_filter('pv/redirects/rewrite_permalinks', '__return_true');
```

It changes what `get_permalink()` returns on public HTML pages, so it covers classic menus, page lists, post loops, and any theme or plugin code that builds a post's link. Each link goes where the redirect would have sent the visitor, for every status code and rule type.

- **Keeps the real URL:** the admin, editor, REST API, admin-ajax, feeds, XML sitemaps, and pages viewed with `?action=no-redirect`.
- **Still goes through the redirect:** links stored as text, such as links typed into content, custom menu URLs, and block-theme navigation links.
- **Page caches:** cached pages keep the old destination until they expire or are cleared. Use [`pv/redirects/changed`](#pvredirectschanged) to clear them when a redirect changes.

## Migration

From Quick Page/Post Redirect (QPPR):

   ```sh
   # 1. Preview: prints the mapping table, writes nothing.
   wp pv-redirects migrate --dry-run

   # 2. Migrate (copy-on-migrate; QPPR data stays in place until you are ready).
   wp pv-redirects migrate

   # 3. Verify the migrated redirects, then deactivate QPPR to avoid competing redirects.
   # Optional: remove copied QPPR data only after taking a backup.
   wp pv-redirects migrate --delete-source
   ```

| QPPR source | PV target | Notes |
|---|---|---|
| `quickppr_redirects` map | `pv_redirects` rows | Value string becomes destination + status (301 or QPPR's global type) |
| `_pprredirect_active` + `_pprredirect_url` | `_pv_redirect_active`, `_pv_redirect_to` | Per-post redirects |
| `_pprredirect_type` (301/302/307) | `_pv_redirect_status` | `meta` type warns and falls back to 301 |
| `ppr_override-casesensitive` | `settings.case_sensitive` | Only when `1` |
| `ppr_override-redirect-type` | `settings.default_status` | `meta` warns and falls back to 301 |
| `ppr_override-active` | `settings.enabled=false` | Warned: redirects stay disabled until re-enabled |

**Dropped from QPPR by design** — each is counted and reported during migration, never migrated: jQuery link rewriting, `rel=nofollow`, new-window targets, meta-refresh (JS or tag), per-page link rewriting, admin pointers, FAQ RSS, redirect columns, and hits counting. To have permalinks on public pages link straight to destinations, use [`pv/redirects/rewrite_permalinks`](#pvredirectsrewrite_permalinks).

## Tests

   ```sh
   composer test
   ```

Requires Docker (wp-env). `composer env:start` / `composer env:stop` manage the test environment.

## License

The PV Redirects plugin is open-sourced software licensed under the [GNU General Public License v3.0 or later](https://spdx.org/licenses/GPL-3.0-or-later.html).
