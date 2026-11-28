# Subtitle metadata integrity: upload, moderation, Browse and RSS

HP reproduction: an already-approved release named `22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL` had NULL canonical `subtitles` and `subtitle_language`. The existing RSS filter `q=22, subtitle_language=Danish` found no canonical Danish metadata. The underlying bug was upload/moderation permitting that mismatch.

## Fix

- Extracting a torrent info name now yields canonical `subtitles=da` when a standalone `DKSUBS` marker is present and no stronger NFO subtitle listing exists. Explicit NFO remains authoritative and can trigger a moderation mismatch.
- `TorrentMetadataQuality` flags `dksubs_subtitle_mismatch` if persisted metadata contains no Danish subtitles despite DKSUBS in the release name. Moderation queue and API surface it as a critical quality issue.
- Publishing enforces the check inside shared `PublishTorrentAction` for web and API. With both fields blank, an authorized moderator can explicitly confirm they verified Danish subtitles via `confirm_danish_subtitles=1`; the action persists `subtitles=da` before publication. Without confirmation, publishing fails and torrent stays pending. If fields contradict DKSUBS, approval is blocked and staff should reject for correction rather than overwrite explicit metadata.
- No inference by Browse/RSS at read time. Both use shared alias handling for Danish/da and comma-separated values like `da,se,no`.
- Browse live search refreshes results when metadata filters change, rather than leaving stale rows.

## Already published records

No silent rewriting of approved data. Existing bad rows must be reviewed and corrected via controlled operations before RSS can match. DKSUBS is evidence but not proof of subtitle contents.

No migrations/new dependencies. Tests cover extraction, moderation guard (web/API), confirmation persistence, Browse/raw/saved RSS, aliases, and frontend filter refresh.
