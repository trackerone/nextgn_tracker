# Subtitle metadata integrity: upload, moderation, Browse and RSS

HP reproduction: an approved release `22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL` had both subtitle metadata fields NULL. Filtered RSS correctly excluded it. The actual bug was allowing incomplete upload metadata through moderation.

Release-name parser supports token-delimited `DKSUBS` / `DANISHSUBS`, `SWESUBS` / `SE-SUBS`, `NORSUBS`, `FINSUBS`, `ENGSUBS`, and German/French/Spanish/Dutch/Polish/Portuguese equivalents. A filename can indicate more than one language. `NORDICSUBS`, `SCANDISUBS`, `MULTISUBS` cannot safely expand into individual languages: require a recorded language list, never guess.

- Extract specific subtitle markers as metadata suggestions at ingestion; explicit NFO subtitles remain authoritative.
- Metadata quality flags missing/mismatched advertised languages; the existing moderation queue and API show the finding.
- Shared PublishTorrentAction blocks approval if recorded languages contradict the marker. If named language markers exist but metadata is blank, an authorized moderator may explicitly verify *all* advertised languages, which are then persisted before publication. Generic group markers without a language list are blocked.
- Browse and RSS read only persisted canonical metadata, and share language aliases for filters (`Danish=da`, `Swedish=sv=se`, comma-separated values such as `da,se,no`).
- Browse refreshes results when filters change, rather than leaving stale rows.

Existing approved torrents are **not** silently rewritten; perform verified, audited corrections separately. No migration or new dependencies.
