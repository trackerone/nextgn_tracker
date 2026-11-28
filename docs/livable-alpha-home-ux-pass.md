# Livable Alpha – Focused Home UX pass

Date: 2026-11-28. Scope: authenticated `/home` only; read-only source review and first incremental UX repair.

## Problem confirmed in the source

The prior Home controller and Blade view rendered a ratio summary, pending tasks, an onboarding checklist, upload and community promotions, recent torrents, forum threads and private conversations. This repeated Browse, account, forum and inbox screens, requiring several separate queries and leaving no obvious next action. The main navigation also called this page "Dashboard", a technical label that did not tell members its purpose.

## Decision

Home is a **discovery entry point**, not another account dashboard. Prioritize:
1. A search that submits `q` directly into the existing permission-protected Browse route.
2. A tightly bounded "New in the library" list with release metadata and swarm health. The full filters and RSS workflows remain in Browse.
3. Only **nonzero, actionable** personal follow, upload or staff queue signals. Suppress empty attention cards.

Keep community activity on Forum, private messages in Messages, ratio/classes in the header and My account, upload management in My uploads, and configuration in Sysop. No new personalized recommendation algorithms, site-wide settings, client JavaScript or duplicate RSS surface.

## Safety and regression checks

- Uses the existing server-side `torrent.browse` gate and `Torrent::visible()` query. A denied user sees neither search nor torrent titles.
- Uses `TorrentMetadataView::mapByTorrentId()` for the release year; Home does not bypass the canonical metadata read boundary.
- Search uses existing `GET /torrents?q=...` validation and authorization, not a second search implementation.
- Removes forum and conversation queries from Home; these are still accessible through the existing permission-protected routes.
- Existing account and header statistics are unchanged; the duplicated Home ratio card is removed.
- New tests check search handoff, visibility denial, reduced Home surface and role-aware navigation.

## Follow-up tasks (not claimed fixed here)

P0 / verify on HP: login, Browse search including live search behavior, torrent details/download, forum and PM rendering, and permission isolation using ordinary-user and uploader accounts.
P1: Mobile layouts across Browse, details, account and user menus; upload rejection recovery; client onboarding; RSS-from-Browse walkthrough.
P2: Real discovery personalization only after representative catalog and follow data can justify it. The current newest-releases list is explicitly **not** a personalized recommendation feed.

**Limitations:** Source-level and GitHub CI checks cannot verify the live HP Debian deployment, its database, Chromium screenshots or actual interactive browser behavior. Those require access to the test server.
