---
title: "0016: Check redirect destinations in an opt-in daily cron that only reports"
description: "An off-by-default daily job checks each distinct destination on a back-off schedule, stores results in its own non-autoloaded option, and never edits a redirect."
status: accepted
date: 2027-01-01
decision-makers: "Spenser Hale (request and rulings), Claude (design)"
---

## Context

Redirect rules outlive the pages they point to. Some live sites also hold rules whose destination
has no real domain, such as `http://some-section/some-page/`; visitors get a browser error and
nothing in the plugin shows it. [ADR-0014](0014-validate-destinations-without-rewriting.md)
decided that a single-label host may be intentional and must not be rewritten.

The front-end read path must stay one autoloaded option ([ADR-0002](0002-computed-autoloaded-map.md)).
Checks cost queries or HTTP requests, so they must be rare, bounded, and absent when not wanted.

## Options considered

1. **Daily cron, state keyed by destination (chosen)**: rules that share a destination share one
   check. A changed destination has no entry, so it is due; an entry no rule uses is dropped. Rules
   themselves are not touched.
2. **Daily cron, state keyed by rule**: maps directly to the table, but repeats the same check for
   every rule with the same destination and needs its own comparison to notice a change.
3. **Check when a redirect is saved**: immediate feedback, but it slows saving, and misses pages
   that disappear later and every rule that already exists.
4. **Store results in `pv_redirects_map`**: one option less, but it makes every front-end request
   load data only an administrator reads.

## Decision

We will check destinations in one daily cron event that exists only while the
`validate_destinations` setting is on, keep the results in the non-autoloaded option
`pv_redirects_validation` keyed by destination, and only ever report.

- **Three verdicts.** `broken` needs evidence: no real domain, a redirect loop, HTTP 404 or 410, or
  three checks in a row without any answer. Everything that cannot be proved either way is `unknown`.
- **Any 2xx or 3xx answer passes** (Spenser's ruling). Redirects are not followed.
- **Local addresses are looked up in the database first.** Only when that suggests a missing page
  does one request to the site itself decide, so a page a plugin generates is not called broken.
- **Traffic is capped by request, not by address**: at most 3 HTTP requests per daily run, counting
  GET fallbacks and requests to the site itself.
- **"Check all" is paced, not a burst** (Spenser's ruling): a one-time event checks everything again
  with at most 5 requests, and schedules another 15 minutes later until nothing is left.
- **The setting stays out of the map snapshot**, so switching it does not fire
  `pv/redirects/changed` and make cache plugins purge a site whose redirects did not change.

## Consequences

- With the setting off there is no cron event and no check.
- A site with many external destinations needs many days for a first pass (100 addresses: 34 days
  or more). "Check all" does it in about 5 hours.
- An address that redirects to a page that no longer exists passes.
- A page deleted just after it passed can go unreported until its next check, up to 30 days for
  addresses settled in the database and 90 days for those settled by a request.
- A server that cannot make outgoing requests reports external addresses as unanswered. The message
  says so.
- The `validation` field in REST and the WP-CLI columns are public interfaces.

## Revisit when

Redirects that end at a missing page go unnoticed often enough to matter, or the state option grows past a size that is comfortable in one row.

## Links

- Spec: [Redirects](../specs/redirects.md)
- Plan: [Redirect validator](../plans/2027-01-01-redirect-validator.md)
