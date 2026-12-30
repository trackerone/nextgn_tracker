# NextGN Codex Agent Guide

This file defines default operating rules for Codex agents in this repository.

## Release freeze (read first)
* The only goal is the closed alpha defined in `docs/V1.md`.
* No new features, pages or abstractions unless `docs/V1.md` lists them.
* A new idea goes under "Later" in `docs/V1.md`. Do not build it.
* Never change production code only to make a test pass. If the test is wrong, say so.
* Reproduce a reported bug with a failing test before fixing it.
* Search for existing code before adding a class. Delete what your change makes redundant.
* A doc or a green CI run is not proof that a user flow works. State what was not run for real.

## NextGN working rules
* Prefer the smallest correct diff
* Never weaken lint, tests, or CI gates
* Verify repository conventions from existing code before introducing new patterns
* Avoid unrelated cleanup in feature or fix branches
* Add or update tests when behavior changes
* Keep PRs narrow and reviewable
* Preserve existing architecture unless the task explicitly requires structural work
* When unsure, choose the safest conservative implementation and explain the tradeoff

## Definition of done
* Code change is complete
* Relevant tests pass
* Linting remains green
* Summary explains what changed, risks, and next step

## Non-negotiable torrent metadata rules
* All metadata reads must go through `TorrentMetadataView`.
* No fallback logic outside `TorrentMetadataView`.
* No direct use of legacy metadata fields in views.

## Non-negotiable tracker & protocol rules
* **Inactive seeders are valid:** Zero byte deltas (`uploaded`, `downloaded`, `left` unchanged) with `event=null` must never be treated as duplicate announces or rate-limit violations unless the elapsed time since `last_announce_at` is below the configured minimum announce interval.
* **Stopped events return empty:** Announce requests with `event=stopped` must delete/remove the peer state and immediately return an empty peer list without querying active peers.
* **Binary byte safety:** Raw 20-byte fields (`peer_id`, `info_hash`) are arbitrary binary strings, never valid UTF-8. Always handle them as binary (`VARBINARY`/`BYTEA` in SQL) and hex-encode them (`bin2hex`) before logging, serializing to JSON, or rendering in text.
* **BEP 23 compact mode & address family separation:** Default peer responses must support compact binary encoding (`compact=1`) and strictly separate IPv4 and IPv6 peers so clients only receive reachable endpoints.
* **Swarm distribution & `numwant`:** Skip peer queries completely when `numwant <= 0`. When selecting peers, randomize distribution rather than always returning the most recently announced peers, and avoid serving seeders to other seeders.
* **Concurrency & race conditions:** Expect simultaneous announces for the same `(torrent_id, user_id, peer_id)`. Database writes must safely handle duplicate-key race conditions on initial peer insertion (e.g., atomic upserts or exception retries), not rely solely on `lockForUpdate()` for non-existent rows.
* **Localization:** Never hardcode user-facing or client-facing error strings in PHP classes; route them through Laravel translation keys.

## Mission and scope
* Keep changes narrow, reviewable, and safe for semi-automation.
* Preserve existing CI quality gates (linting, static analysis, tests, builds).
* Do not add auto-merge or direct-to-main automation.
* Prefer workflows that prepare structured artifacts/comments over workflows that push code without review.

## Safe execution defaults
* Assume smallest possible scope first.
* Avoid broad refactors unless required to satisfy the requested task.
* Reuse existing project commands before introducing new tooling.
* Keep commits atomic where possible.

## Stack and conventions to verify before changes
* Backend uses Laravel + PHP 8.4 with PSR-12 style.
* Frontend is Laravel Blade-first: Vite provides the asset/build pipeline, Tailwind provides styling, and React is limited to isolated interactive widgets mounted into Blade views (no full SPA or React takeover of core tracker flows).
* Use repository services/actions/policies patterns already present under `app/`.
* For database access, use Laravel database abstractions and prepared statements.

## Required checks before proposing merge
Run relevant existing checks for touched areas:
* `composer lint`
* `composer analyse`
* `composer test`
* `npm run build` (for frontend or asset changes)

If checks cannot be run locally, explicitly state what remains unverified.

## Automation guardrails (Autopilot v1)
* Issue-driven automation must stay issue-scoped and explicit.
* PR automation should assist review with summaries/checklists, not bypass reviewers.
* Nightly automation can run maintenance checks and open/report findings, but must not auto-merge.
* Any write automation should target dedicated branches and pull requests only.
