# 2026-12-24 — State-changing actions run only by POST

## What changed

- `Dispatcher::dispatch()` ignores any `op` that does not arrive by POST, except the
  read-only links in `Dispatcher::LINK_OPS` (`openDocument`, `downloadPdf`). POSTs keep
  going through the WHMCS token check.
- New `DispatcherTest`, on minimal stand-ins for the WHMCS database layer and token check
  (`tests/Stubs/`). It runs every action by GET, by POST with a bad token and by POST with a
  valid one, plus the document links and the authorization return.
- `squizlabs/php_codesniffer` and the other dev dependencies updated within their ranges.
- `Platform::VERSION` is now `1.0.8`, matching the release tag. It had stayed at `1.0.0`, so an
  admin could not tell in WHMCS which release was installed. Bump it on every release.

## Why

Every state-changing action should go through the WHMCS token check, which covers POST. This
completes what journal 012 did for logout.

## Decisions

- One gate with a list of what a link may do, instead of a check per action: a new action is
  protected by default.
- `downloadPdf` stays a link although it may ask Moloni ON to export the PDF first: it changes
  nothing in the plugin.

## Left undone

- Not exercised on a real WHMCS (licensed install) here: the stand-ins only prove the routing,
  not the real token check.
