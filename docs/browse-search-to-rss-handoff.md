# Browse search → saved RSS feed (Livable Alpha)

Date: 2026-11-28. Scope: use existing Browse, saved-view and RSS preset flows; do not build a duplicate search or a new automation service.

## Observed gaps from main

- Browse accepts release separators such as `22 jump` for `22.Jump.Street`; RSS originally compared the literal text and could silently return zero matching items.
- Saved views can retain search directives (e.g. `rg:NTB year:2014`) inside `q`. The RSS normalizer previously treated the entire string as literal text. The shared alias parser now resolves them to RSS metadata filters while preserving explicitly supplied fields.
- Browse already exposed a temporary RSS URL but not the *save preset* path alongside the search result, even though the existing account preset flow supports query prefill.
- A year selected in Browse could be dropped when saving a view or pre-filling its RSS preset.

## Changes

- Add **Save this search as RSS feed** next to Browse results. It links to the existing account RSS preset creation form with current normalized filters; saving creates a stable, named preset URL under **My account → RSS feeds**.
- Carry supported `year` through the existing saved-view → preset creation flow and validate it on preset save.
- Normalize RSS search aliases with `TorrentSearchExpression` (the same parser used by Browse), and normalize release-name separators before RSS text matching.
- Keep immediate unpersisted **RSS for this search** link for those who only need to copy a temporary filtered feed URL.
- Add server regression tests for the complete handoff and link permissions, plus Node-based simulated DOM tests of Browse's existing two-character live search and results replacement. Run the Node test in the existing Vite workflow.

## Security and limits

RSS tokens remain private and access-controlled; no new public endpoints, permissions, database schema, background jobs, or custom JavaScript libraries. Server-side RSS still filters by visibility and download eligibility. A filtered URL is not an automated downloader.

Live behavior on the HP Debian server and mobile browser remains to be verified after the GitHub checks. The JS smoke test exercises the current page script with a simulated DOM, not a rendered Chromium session.
