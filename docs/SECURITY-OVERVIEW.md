# Security overview

NextGN Tracker assumes hostile network conditions and uses layered Laravel controls across the web UI, API, tracker protocol endpoints, uploads, and operations.

## Application surface

- **Authentication**: Email/password sessions are CSRF-protected and rate limited. Banned or disabled users are blocked by active-user middleware.
- **Roles and permissions**: Role level middleware, staff middleware, gates, and policies protect admin, moderation, forum, torrent, and log surfaces.
- **Tracker endpoints**: `/announce/{passkey}` and `/scrape/{passkey}` require a valid passkey for an active user. Announce requests are throttled, normalized, checked against torrent access rules, and answered with bencoded responses.
- **API clients**: First-party JSON routes use browser/session auth. The current stateless API contract is HMAC API-key auth for `GET /api/user` with `X-Api-Key`, `X-Api-Timestamp`, and `X-Api-Signature`.
- **Uploads**: Torrent/NFO uploads use centralized validation, MIME/extension/size limits, sanitization, duplicate detection, metadata persistence, and audit/security telemetry.

## Headers and transport

- `SecurityHeadersMiddleware` and `ResponseGuard` apply security headers such as CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, and related response hardening.
- Terminate TLS at the platform/load balancer and run production with `APP_ENV=production` and `APP_DEBUG=false`.
- Keep session and XSRF cookies secure for production deployments.

## Data protection

- Use Laravel Eloquent, query builder, or existing repositories; do not add raw user-input SQL, mysqli, or global database handles.
- Store secrets only in environment/platform configuration. Never commit app keys, API keys, HMAC secrets, provider tokens, passkeys, or passwords.
- Do not log passkeys, API keys, HMAC secrets, provider tokens, raw announce IDs, or plaintext passwords. Security-sensitive events should go through the configured security log/audit surfaces.

## Operational safeguards

- Run migrations as an explicit release step before serving production traffic.
- Run queue workers and the scheduler as separate processes when queued jobs or scheduled commands are enabled.
- Rotate passkeys and API credentials if compromise is suspected, then review audit/security logs for related activity.


## Production hardening controls to enforce

- `NEXTGN_PRODUCTION_HARDENING=true` must be enabled in production.
- HMAC API requests should enforce nonce replay protection with `API_REQUIRE_NONCE=true`.
- Legacy API key compatibility (`SECURITY_API_ALLOW_LEGACY_KEYS`) should be disabled in production.
- Scrape requests enforce a hard cap of 50 `info_hash` values per request.
- Validate readiness with `php artisan nextgn:production-check` before public exposure.

## API request signatures

Sign the uppercase method, raw request target, Unix timestamp in seconds, nonce and body joined by LF bytes. Use lowercase hexadecimal HMAC-SHA256 with the per-key signing secret. GET uses an empty body, so its payload ends in LF. Only omit the nonce field when nonce enforcement is disabled and the header is absent.

For example, the bytes to sign are `GET\n/api/user?b=1&a=x%20y&a=z\n1700000000\nexample-nonce\n` where each `\n` denotes one LF. Send the signature in `X-Api-Signature` and the matching nonce in `X-Api-Nonce`.

**Breaking change** — Sign the final path including the API prefix and the exact query as transmitted, without scheme, host or fragment. Preserve ordering, duplicates and escaping. Do not append a question mark for requests without a query. Update clients and preserve the target through proxies before rollout. Path-only signatures for requests with queries and stripped prefixes are rejected.

## Migrating legacy API keys

Legacy plaintext and global HMAC keys are disabled by default. Before deployment, issue a new per-key credential from the account API key settings for each existing legacy client. Replace the client key and use its final 64-character secret as text for signing. Verify a signed GET to `/api/user` and revoke the old key. Upgrading plaintext storage alone does not replace the global signing secret.

Remove any explicit `SECURITY_API_ALLOW_LEGACY_KEYS=true` override or set it to false, then rebuild cached configuration with `php artisan config:cache` and restart long-running workers.
