# Browse and RSS: Danish subtitles and DKSUBS fallback

Observed on the HP test server: `22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL` has NULL in both `torrent_metadata.subtitles` and `torrent_metadata.subtitle_language`. An RSS preset with `q=22` and `subtitle_language=Danish` therefore matched zero. Changing a Browse metadata field also left an old live-search result list visible because its JavaScript change handler only cancelled requests.

This patch corrects both behaviors:

- The canonical `TorrentMetadataView` infers **only Danish subtitles** (`da`) from a tokenized `DKSUBS` release marker when **both** authoritative subtitle metadata fields are empty. Do not infer Swedish or Norwegian. Populated fields remain authoritative.
- Browse SQL and RSS matching use the same canonical subtitle aliases: Danish/da/dansk and common Nordic-language variants. Both accept comma-separated values such as `da,se,no`; the legacy `se` spelling is treated as Swedish. The Browse query adds a narrowly scoped release-name fallback for DKSUBS without metadata. A tokenized marker is required; `NOTDKSUBSOTHER` must not match.
- Changing filters in Browse schedules the existing debounced refresh to update results and the RSS action instead of leaving stale rows displayed.
- Tests cover raw RSS, saved RSS, Browse with both aliases, populated comma-separated metadata, explicit non-Danish metadata, and stale Browse filter changes.

No migration or external dependency is needed. This is a conservative read-side inference: existing records are not rewritten, and any future canonical subtitle metadata takes precedence. The HP test server still needs manual browser verification after CI.
