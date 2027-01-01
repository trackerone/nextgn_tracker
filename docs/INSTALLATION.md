# Installation and First Boot (Ubuntu 24.04 LTS)

Operator-focused setup guide for a fresh local or test environment.

## 1) Prerequisites

Baseline platform for this guide: **Ubuntu 24.04 LTS**.

For complete version and platform requirements, see [STACK-BASELINE.md](STACK-BASELINE.md).

Local requirements summary:

- PHP **8.4+** with extensions: `bcmath`, `ctype`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`.
- Composer **2.7+**.
- Node.js **20.x to 25.x** and npm **10+**.
- A supported SQL database (MySQL/MariaDB, PostgreSQL, SQL Server, or SQLite).

## 2) Clone repository

```bash
git clone https://github.com/trackerone/nextgn_tracker.git
cd nextgn_tracker
```

Common failure:
- `Repository not found`: verify GitHub org/repo name and access rights.

## 3) Create environment file

```bash
cp .env.example .env
```

Then set at least for **local development only**:

```env
APP_NAME="NextGN Tracker"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/nextgn_tracker/database/database.sqlite

CACHE_DRIVER=file
QUEUE_CONNECTION=database
SESSION_DRIVER=file
```

For SQLite local setup:

```bash
mkdir -p database
touch database/database.sqlite
```

Common failure:
- `could not find driver`: install/enable the missing PDO extension for your selected DB driver.

## 4) Install dependencies

```bash
composer install
npm install
```

Common failures:
- Composer platform errors: run `php -v` and `composer check-platform-reqs` to confirm PHP/extensions.
- npm dependency resolution issues: remove lock/artifacts and reinstall:

```bash
rm -rf node_modules
npm install
```

## 5) Generate key, migrate database, and prepare runtime

```bash
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan db:seed --class=RoleSeeder
php artisan db:seed --class=CategorySeeder
```

Common failures:
- `No application encryption key has been specified`: rerun `php artisan key:generate`.
- Migration errors: verify DB credentials and DB service availability.

On a fresh installation, run `php artisan app:create-sysop` once from a trusted interactive terminal after migrations and before opening registration. Enter the name and email, then enter and confirm the password at the hidden prompts. Never put the password in arguments, environment variables or deployment logs. The command creates a verified account and audit record and refuses to run if a sysop already exists.

Sign in over HTTPS, save the recovery codes securely and confirm the authenticator code before opening the dashboard. Sign out and confirm that the next login requires a second factor. Do not run this interactive step in automated upgrades or use it for password recovery.

## 6) Start local services

These commands are for local development. Production Docker deployments use FrankenPHP/Caddy as the web runtime and do not rely on PHP's built-in development server. FrankenPHP worker mode is not enabled yet.

Terminal 1:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Terminal 2:

```bash
npm run dev
```

Terminal 3 (when queue driver is `database`/`redis`):

```bash
php artisan queue:work --tries=3 --timeout=90
```

Common failure:
- Jobs stuck in queue: run `php artisan queue:failed` and inspect worker output.

## 7) Validate local installation

```bash
php artisan about
php artisan test
npm run build
```

If `npm run build` fails, check Node/npm versions first:

```bash
node -v
npm -v
```

## 8) Reset stale caches/config during troubleshooting

```bash
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
php artisan optimize:clear
```

Use this after `.env` changes, DB driver changes, or route/config edits that do not appear to apply.


## Related guides

- For frontend/npm/Vite details, see [FRONTEND-SETUP.md](FRONTEND-SETUP.md).
- For production deployment and runtime operations, see [PRODUCTION-OPERATIONS.md](PRODUCTION-OPERATIONS.md).


## Local function-test fixes

The upload form accepts a torrent and optional NFO first. Use **Analyse files** to preview detected metadata before submitting. DOS/CP437 NFO artwork and Windows-1252 text are converted to UTF-8; unmarked legacy encodings remain heuristic. Multiple distinct IMDb IDs trigger a collection warning instead of silently choosing one film.

Existing uploads can have padding included in their stored file count and display size. Preview corrections, then apply them explicitly:

```bash
php artisan torrents:refresh-file-stats
php artisan torrents:refresh-file-stats --apply
```

This updates database statistics only. It does not rewrite stored `.torrent` payloads, hashes, pieces, or announce URLs.

After merging the route fix, a test server with the earlier manual `routes/web.php` patch should inspect `git diff -- routes/web.php`. If that diff contains only the already-merged route move, restore that file before pulling. Preserve any other local changes. Rebuild assets and clear route/view caches after updating.
