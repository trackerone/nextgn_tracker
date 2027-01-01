# Production Operations

Laravel-native runbook for deployment, updates, and recovery.

## Recommended production platform

For detailed server/runtime requirements, use [STACK-BASELINE.md](STACK-BASELINE.md) as the canonical baseline.


- Ubuntu **24.04 LTS** host baseline.
- Production Docker web runtime: **FrankenPHP/Caddy** with PHP **8.4+**.
- Node **20.x–25.x** for asset builds.
- Redis **7+** for production cache/queue.
- MySQL/MariaDB/PostgreSQL recommended for production DB.

## Required production environment

For hardening rationale and full controls, see [security/production-hardening.md](security/production-hardening.md).


```env
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...
APP_URL=https://your-domain.example
TRACKER_ANNOUNCE_URL=https://your-domain.example/announce/%s
TRUSTED_PROXIES=127.0.0.1,::1,172.16.0.0/12
NEXTGN_PRODUCTION_HARDENING=true
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=90
```

Set database/cache/queue/session values for your environment before boot.

## HTTPS and public URL policy

Production deployments must be served through HTTPS at the public edge, typically by placing the Laravel/FrankenPHP runtime behind a TLS-terminating reverse proxy or platform load balancer. Plain `http://localhost` and `http://127.0.0.1` values are acceptable only in local development `.env` files and must not be copied into production secrets.

Set `APP_URL` to the canonical public HTTPS origin for the site. Set `TRACKER_ANNOUNCE_URL` to the public HTTPS announce endpoint, including the `%s` passkey placeholder when the deployment uses passkey announce URLs. Keep both values aligned with the hostname users and clients actually reach so generated links, redirects, storage URLs, and torrent announce metadata use the production HTTPS origin.

If TLS terminates before the application container, configure the reverse proxy or hosting platform to forward the original client IP, scheme, and host headers. Keep `TRUSTED_PROXIES` restricted to the internal proxy network; the default supports normal Docker bridge networks without trusting public clients.

## First production deployment (copy/paste order)

```bash
git clone https://github.com/trackerone/nextgn_tracker.git
cd nextgn_tracker
cp .env.example .env
```

Set production env values in `.env` (or platform secret manager), then run:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build
php artisan key:generate --force
php artisan migrate --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan nextgn:production-check
```

On a fresh installation, run `php artisan app:create-sysop` once from a trusted interactive terminal after migrations and before opening registration. Enter the name and email, then enter and confirm the password at the hidden prompts. Never put the password in arguments, environment variables or deployment logs. The command creates a verified account and audit record and refuses to run if a sysop already exists.

Sign in over HTTPS, save the recovery codes securely and confirm the authenticator code before opening the dashboard. Sign out and confirm that the next login requires a second factor. Do not run this interactive step in automated upgrades or use it for password recovery.

Common failure points and fixes:
- `APP_KEY` error: rerun `php artisan key:generate --force` and persist value in secrets.
- DB connection failed: verify host/user/password/database/port and network ACLs.
- Production check fails: align settings from `docs/security/production-hardening.md` before go-live.

## Runtime processes

Run the web, queue, and scheduler as separate processes/services. The production Docker image starts the web process through FrankenPHP/Caddy after the entrypoint validates production environment variables and warms Laravel caches. It serves the application from `public/` and honors the platform-provided `PORT` environment variable, defaulting to `10000`.

```bash
sh /app/tools/entrypoint.sh
php artisan queue:work --sleep=3 --tries=3 --timeout=60
php artisan schedule:run
```

- The web process must not use PHP's built-in development server in production.
- FrankenPHP worker mode is intentionally not enabled in this slice; evaluate it later only after compatibility and load testing.
- Queue workers: restart after each deploy with `php artisan queue:restart`. Start a dedicated replica of the same image with `NEXTGN_PROCESS=worker`. Configure automatic restarts and allow running jobs to finish during shutdown. Use `QUEUE_CONNECTION=database` on web, worker, scheduler and release jobs, with the same database. Apply migrations for `jobs` and `failed_jobs` before enabling producers. The production entrypoint defaults to database and replaces an explicit `sync` with database and a warning. A missing worker leaves jobs waiting. Monitor queue depth and `php artisan queue:failed`. Keep `DB_QUEUE_RETRY_AFTER` above the worker timeout of 60 seconds.
- Run exactly one scheduler. In Docker, start a separate replica of the web image with the same environment and storage, set `NEXTGN_PROCESS=scheduler` and use the default entrypoint. This runs `php artisan schedule:work`. Keep the web service on `NEXTGN_PROCESS=web` (default). Restart the scheduler on deployment and check the `scheduler.tick` heartbeat. If cron already runs `schedule:run` every minute, keep cron and omit the scheduler replica.
- Ghost peers: `tracker:prune-ghost-peers` runs every ten minutes and removes peers whose last announce is at least `TRACKER_GHOST_TIMEOUT_MINUTES` old (default `45`). Use `php artisan tracker:prune-ghost-peers --dry-run` to inspect the current cleanup set without changing data.

## Updating an existing installation

```bash
cd /path/to/nextgn_tracker
git fetch --all
git checkout <release-branch-or-tag>
git pull --ff-only
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
php artisan nextgn:production-check
```

Common failure points and fixes:
- Stale config/feature flags: run `php artisan config:clear` then `php artisan config:cache`.
- Jobs not processing after deploy: confirm worker is running and restart queue workers.

## One-shot release job

The deployment owner runs this step once per release. The hosting platform must
serialize releases. Use the same database, secrets and environment as the app.
Check the database backup first and stop incompatible old processes if required.

```sh
sh /app/tools/release.sh
```

Set this as the release command on the new image, replacing the default command
for that job only. It runs the migration step shown above. Do not run both.
For a source checkout use `sh tools/release.sh` after installing dependencies.
Do not start new web, worker or scheduler replicas until the job exits zero.
On failure, halt the rollout, inspect `php artisan migrate:status` and reconcile
partial changes before retrying. Do not blindly roll back production data.

## Storage permissions and ownership

If write failures appear (`Permission denied`):

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

## Backups and log rotation baseline

- Back up database daily (and before each release).
- Back up `.env`/secret configuration through your platform secret manager policy.
- Rotate and retain application/security logs via platform or OS logrotate policy.

## Troubleshooting quick commands

```bash
php artisan queue:failed
php artisan queue:retry all
php artisan config:clear
php artisan cache:clear
php artisan optimize:clear
php artisan about
```

Use `GET /health` for basic runtime probe.


## Related runbooks

- [Upgrading safely](installation/upgrading.md)
- [Backups and restore](operations/backups-and-restore.md)
- [Monitoring and alerting](operations/monitoring-and-alerting.md)
- [Process management](operations/process-management.md)

## Operational responsibility model

- **Admin/staff panel**: site/community workflows (moderation, users, invites, content, and metadata controls).
- **Sysop operations dashboard**: read-only runtime visibility and operational warnings for production readiness.
- **Root/server shell access**: deployments, package/composer/npm installs, migrations, backups/restores, OS maintenance, and service administration.

The sysop dashboard is intentionally non-destructive and does not expose secrets, `.env` values, or command execution.

### Passive operations vs. active write diagnostics

- Opening **Sysop → Operations** or downloading the Sysop support bundle uses passive status reads. Cache/storage **writeability is reported as unverified**, not healthy, until explicitly tested. A readable cache alone does not prove that the cache can store values.
- The **Run active cache and storage checks** button sends a Sysop-only, CSRF-protected, rate-limited POST. It briefly creates, reads and removes a random cache key and a temporary `ops-*` file under `storage/app`, then displays the outcome on the next dashboard visit.
- The scheduled `php artisan ops:monitor` command still performs active checks so operational snapshots and incident alerts retain real cache/storage write evidence. Passive web views do not initiate these writes.
- Laravel sessions, request telemetry, authentication and normal web request processing may still produce their usual application writes; **passive** here specifically means that no active diagnostic cache/filesystem write probes are triggered by reading the page or exporting its report.
