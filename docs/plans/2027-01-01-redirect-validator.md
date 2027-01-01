---
title: "Plan: redirect validator"
description: "An off-by-default daily job that reports redirect destinations that no longer work."
status: in-progress
date: 2027-01-01
size: bounded
specs: ["redirects"]
---

## Intent

At least 53 rules on 39 live sites point to an address with no real domain, for example
`http://some-section/some-page/`. Visitors get a browser error and nobody is told. Most look like
page paths typed without the leading slash. Destinations also break later, when a page is removed.

Success: an administrator who turns the option on sees which redirects are broken and why, and the
site does almost no work to find out.

## Acceptance criteria

- Off by default. While off: no cron event, no checks, no change in REST output.
- Turning the setting on schedules one daily event; turning it off or deactivating removes it.
- A single-label host is reported as broken on the first run, without a query or request, with the
  path it probably meant. The stored rule is unchanged.
- A published page passes, and a file, archive, custom route, or wildcard destination is unknown.
  None of them causes an HTTP request.
- A local page missing from the database is broken only after the site itself answers 404 or 410.
- Any 2xx or 3xx answer passes.
- One daily run makes at most 3 HTTP requests, including fallback GETs, and at most 200 local lookups.
- "Check all" in the Broken tab and in WP-CLI checks everything again, at most 5 requests at a time,
  15 minutes apart, and stops when nothing is left. Starting it twice does not start over.
- Each pass doubles the wait before the next check, up to a cap. A run with nothing due writes nothing.
- One timeout is not broken. 401, 403, 429, and 5xx are never broken.
- A changed destination is checked on the next run. Entries no rule uses are dropped.
- Results live in a non-autoloaded option, outside `pv_redirects_map`. Uninstall removes them.
- Switching the setting does not fire `pv/redirects/changed`.

## Non-goals

- Rewriting, disabling, or deleting any redirect.
- Email or dashboard alerts, or checks while saving.
- Checking anchors, page content, or wildcard destinations that carry captured text.

## Design

Two classes:

- `DestinationChecker` judges one destination. `classify()` sorts it, without I/O, into `settled`
  (a verdict already), `local`, or `external`. `checkLocal()` and `checkExternal()` do the rest.
- `DestinationValidator` owns the cron event, the state option, the schedule, and the limits.

### State

`pv_redirects_validation`, autoload off: `destination => {status, reason, checked, due, streak, code?}`.
Messages are built for display, so they can be translated and reworded.

### Schedule

`streak` counts checks in a row with the same reason. The wait is `first wait * 2^(streak - 1)`, capped.

| Destination | Passed or cannot be checked | Broken or no clear answer |
|---|---|---|
| Settled without a request | 1, 2, 4, 8, 16, then 30 days | 1, 2, 4, then 7 days |
| Settled by a request | 7, 14, 28, 56, then 90 days | 1, 2, 4, 8, 16, then 30 days |

Due destinations run oldest first, so a backlog is worked through fairly. An entry counts as due up
to 12 hours early, because WP-Cron runs late by a varying amount and would otherwise skip a day.

### Local lookup

1. Follow the site's own rules in memory. A loop is broken. Any other match passes, because the next
   rule's destination is checked separately.
2. `url_to_postid()` finds a published post or page: passes.
3. Nothing found: read the matching rewrite rule. Archives, files, and custom rules are unknown.
4. A rule that asks for one post or page suggests a missing page. One GET to the site itself decides.
   This also covers pages made by plugins and WordPress's own redirects to similar or former slugs.
   Until a request is available an earlier result stands, unless it was a published page.

### External lookup

`wp_safe_remote_head()`, 5 second timeout, redirects not followed. Any 2xx or 3xx passes. A 4xx other
than 429, or a 501, is confirmed with a small GET, because some servers refuse HEAD. If the limit runs
out part-way, the destination stays due.

### Check all

Starting it stores the start time and schedules one event, `pv_redirects_check_all_destinations`.
Each batch runs the same code as the daily check with a limit of 5 requests, for destinations last
checked before the start, then schedules the next batch if any are left. The daily run skips itself
meanwhile, and a lock allows one run at a time, so limits never add up. A repeat
check within 12 hours does not lengthen the wait or count as another silent check: clicking the button
several times is not evidence over time.

Runner-up: one long-running job with pauses. It lost because PHP time limits would end it.

### Results

- Admin table: one line under each destination, and a "Broken" tab. Both only while the setting is on.
- REST: `/redirect-entries` entries gain `validation`, and `source=broken` filters, while on.
- WP-CLI: `wp pv-redirects validation [--status=…] [--format=…]` and `wp pv-redirects check-all`.
- REST: `POST /validation/check-all`; `/redirect-entries` gains `check_all` with the progress, while on.

## Spec delta

- `docs/specs/redirects.md`: ADDED "Destination checks (opt-in)". MODIFIED the settings list, admin,
  CLI, REST, and acceptance criteria.

## Docs impact

- `README.md`: feature, setting, WP-CLI command.
- `readme.txt`: feature and a FAQ entry that discloses the outgoing requests.
- `CHANGELOG.md`: `[Unreleased]` entry.

## Decisions

- [0016: Check redirect destinations in an opt-in daily cron that only reports](../decisions/0016-opt-in-destination-validator.md)

## Tasks

1. Commit this plan and ADR-0016.
2. Add the validator, setting, REST, WP-CLI, admin UI, tests, and docs in one commit.
3. Try it in the development site and record the result here.
4. Add "check all", pass every 2xx and 3xx, and confirm missing local pages with a request.
5. Review by CodeRabbit and Gemini Neon.

## Rulings

- [schedule sync] Sync the cron event inside `RedirectMap::rebuild()` — every settings write and
  activation already ends there, so no request needs a new hook; a site that sets the flag through
  the `pv/redirects/settings` filter runs `wp pv-redirects rebuild` once — cost if wrong: low.
- [off means one read] The admin list request reads the autoloaded settings option to see that the
  flag is off — this is a query only if settings were never saved and there is no object cache, and
  only on that admin request — cost if wrong: low.
- [kill switch] Checks do not depend on `enabled` — a migrated site can be checked before its
  redirects go live — cost if wrong: low.
- [inactive] Inactive per-post redirects are not checked — no visitor reaches them — cost if wrong: low.
- [turned off] Turning the setting off keeps the results — turning it on again must not repeat
  external requests — cost if wrong: low, one leftover option until uninstall.

- [Broken tab] Add a tab instead of only a line per row — the table shows 20 rows a page, so a few
  broken ones among thousands would stay hidden — cost if wrong: low.

## Trial

Development site, WordPress 7.2, 2027-01-01, `/%postname%/` permalinks for the local checks:

- A published page passed; a missing page, a single-label host, and a self-redirect were broken; a
  category archive and a wildcard were unknown.
- Five external addresses: the first run made 3 requests, the second 3 (one address needed HEAD and
  GET), the third and fourth none.
- With entries aged by hand, waits grew 1, 2, 4 days (local), 1, 2, 4, 7 (broken), and 7, 14, 28, 56
  (external).
- The event disappeared on deactivation and when the setting was turned off, and returned on activation.
- On multisite, network deactivation and activation covered a second site, and a path owned by that
  site was unknown.

- "Check all" with nine destinations: the first batch made 5 requests and scheduled the next 15
  minutes later; the second made the last 3 and scheduled nothing. The button in the Broken tab
  started it and then showed the number left.

## Review

Gemini Neon, 2027-01-01, reported nine defects; all were confirmed and fixed with tests where code
changed: overlapping runs, IPv6 called broken, loops that ignored query strings and bypassed addresses,
results lost while waiting for a request, `counts.broken` while off, an empty last page in the Broken
tab, a long "Check all" repeating entries, a post redirecting to its own ID, and stale docs.

CodeRabbit, 2027-01-01, confirmed three defects, all fixed: two runs could both take the lock, a
"Check all" event survived when the daily event was missing, and saving settings closed an open form.
Of its five unconfirmed questions, one was real and fixed (a renamed post redirecting to its new
address); the code ruled out the rest (date format, chain optimization, map type, event arguments).

A second round by both on the fixes found three more, fixed: "Check all" started during a daily run
waited a day, state was left behind when checks went off during a batch, and loops by post ID were
missed over several hops or reported despite `?action=no-redirect`. Declined: rechecking a destination
that was checked in the same second as the click, and a separate record for a change to ADR-0016,
which is not merged yet.

## Deferred

- None.
