---
title: "0013: Announce redirect changes as facts and leave cache clearing to listeners"
description: One action, pv/redirects/changed, reports which redirects and settings changed; the plugin never decides what to purge.
status: accepted
date: 2026-12-16
decision-makers: "Spenser Hale (request), Claude (draft)"
---

## Context

A page cache can hold a page that now redirects, a redirect that has since changed, or, with [permalink rewriting](0012-opt-in-permalink-rewriting.md) on, a link to an old destination. Cache plugins have nothing to listen to. Standalone redirects save no post, and per-post redirects saved from the editor reach the map at `shutdown`, after a cache plugin may already have purged on save. `pv/redirects/map_rebuilt` fires on every rebuild, including ones that change nothing, and does not say what changed.

## Options considered

1. **One action that reports what changed (chosen)**: each redirect with its request, post ID, and before and after state, plus changed settings.
2. **The same action with a "purge the whole site" flag**: simpler for basic listeners, but the plugin does not know where a post is linked. A listener that does know could clear three pages instead of a whole site.
3. **Built-in support for specific cache plugins**: works without setup, but ties this plugin to other plugins' APIs.

## Decision

We will fire `pv/redirects/changed` after a rebuild is stored, only when its result differs, and report facts without purge advice, because only the listener knows which pages are affected.

## Consequences

- The payload is a public interface. Adding keys is safe; renaming or removing them is a breaking change.
- `before` and `after` hold the final destination, so a redirect is also reported when a later hop in its chain changes.
- The event compares the previous map with the new one, so every write path is covered without its own code, and bulk writes that rebuild once fire once.
- If the map did not exist before, every redirect is reported as added. That is accurate: nothing redirected without it.
- Sites without a listener keep today's behavior: cached pages stay until they expire.

## Revisit when

Listeners need something the before and after state cannot tell them, such as who made the change.

## Links

- Spec: [Redirects](../specs/redirects.md)
- Plan: [Redirect change event](../plans/2026-12-16-redirect-change-event.md)
