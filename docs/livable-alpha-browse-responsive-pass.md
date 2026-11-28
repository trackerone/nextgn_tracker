# Livable Alpha – Responsive Browse Results

Date: 2026-11-28

## Observed source-level issue

Both grouped and flat Browse results used seven-column tables inside `overflow-x-auto` wrappers at phone and tablet widths. The combination required horizontal scrolling to see Seed, Leech, Added and Download. This conflicted with the established compact, low-friction Browse direction.

## Scope of this PR

- Keep one semantic server-rendered table per family in grouped mode, and the existing flat table in flat mode.
- Use responsive CSS to present each release row as a compact, two-column summary through 1199px (no forced sideways table scroll). Release title and Download span both columns.
- Expose existing per-cell labels via `data-label` and CSS; the actual table headers remain in the DOM for assistive technology.
- Preserve the seven-column compact table and existing filters, metadata presentation, search, RSS and permissions at desktop widths.
- Keep empty-state `colspan` cells readable; do not introduce any duplicate data fetching or JS.
- Add a contract regression covering grouped and flat results and breakpoint styles.

## Verification and boundaries

GitHub PHP/static/CI checks protect rendered markup. This change does not claim physical device verification. Check on the HP server after deploying: phone portrait (320–430px), tablet (768–1199px), desktop (1200px+), long torrent names, empty results, authorized versus denied Download, grouped and flat view modes.

Separate follow-up: live search behaviour (starting at two characters), stale-result protection, a `22 jump` dataset test, RSS creation from the current Browse filter and consistent layout width across the wider product. Do not rebuild search unless the live environment shows an actual failure.
