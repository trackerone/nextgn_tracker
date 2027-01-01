<?php

declare(strict_types=1);

use App\Http\Middleware\ActiveUserMiddleware;
use App\Http\Middleware\ApiKeyHmacMiddleware;
use App\Http\Middleware\EnsureAdminTwoFactorAuthentication;
use App\Http\Middleware\EnsureFeaturePermission;
use App\Http\Middleware\EnsureTorrentModerationTask;
use App\Http\Middleware\LockdownModeMiddleware;
use App\Http\Middleware\OperationsRequestMetrics;
use App\Http\Middleware\RequestGuard;
use App\Http\Middleware\ResponseGuard;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\RepositoryServiceProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewServiceProvider;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: static function (): void {
            Route::middleware('lockdown')->group(__DIR__.'/../routes/tracker.php');

            $guards = [];
            foreach (config('permission_routes') as $permission => $names) {
                foreach ($names as $name) {
                    $guards[$name] = 'permission:'.$permission;
                }
            }
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $guard = $guards[$route->getName()] ?? null;
                if ($guard !== null && ! in_array($guard, $route->middleware(), true)) {
                    $route->middleware($guard);
                }
            }
        },
    )
    ->withProviders([
        FilesystemServiceProvider::class,
        ViewServiceProvider::class,
        AppServiceProvider::class,
        AuthServiceProvider::class,
        EventServiceProvider::class,
        RepositoryServiceProvider::class,
    ])
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('pm:digest daily')->dailyAt('07:00')->withoutOverlapping(60);
        $schedule->command('pm:digest weekly')->weeklyOn(1, '07:30')->withoutOverlapping(60);
        $schedule->command('users:promote-newbies')->hourly()->withoutOverlapping(60);
        $schedule->command('hnr:evaluate')->hourly()->withoutOverlapping(60);
        $schedule->command('tracker:prune-ghost-peers')
            ->everyTenMinutes()
            ->withoutOverlapping(10);
        // A scheduler heartbeat is distinct from task definitions or queue counts.
        $schedule->call(static function (): void {
            app(\App\Services\Operations\OperationsTelemetry::class)
                ->job('scheduler.tick', 'succeeded');
        })->name('ops:scheduler.tick')->everyMinute();
        $schedule->command('ops:monitor')->everyFiveMinutes()->withoutOverlapping(10);
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Both protocol fields may start or end with whitespace or NUL bytes.
        $middleware->trimStrings(except: ['info_hash', 'peer_id', 'nfo_text']);

        $middleware->alias([
            'moderation.task' => EnsureTorrentModerationTask::class,
            'api.hmac' => ApiKeyHmacMiddleware::class,
            'permission' => EnsureFeaturePermission::class,
            'lockdown' => LockdownModeMiddleware::class,
        ]);

        $middleware->append([
            SecurityHeadersMiddleware::class,
            RequestGuard::class,
            ResponseGuard::class,
            OperationsRequestMetrics::class,
        ]);

        // API routes that also use web must read their cookie before lockdown,
        // while anonymous requests must be blocked before auth redirects.
        $middleware->appendToPriorityList(
            \Illuminate\Session\Middleware\StartSession::class,
            LockdownModeMiddleware::class,
        );

        $middleware->web(append: [
            LockdownModeMiddleware::class,
            ActiveUserMiddleware::class,
            EnsureAdminTwoFactorAuthentication::class,
        ]);

        $middleware->api(prepend: [
            LockdownModeMiddleware::class,
            'throttle:60,1',
        ]);

        $middleware->api(append: [
            ActiveUserMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->reportable(function (AuthorizationException $exception, Request $request): void {
            $routeName = (string) ($request->route()?->getName() ?? '');

            if (! str_starts_with($routeName, 'torrents.')
                && ! str_starts_with($routeName, 'api.torrents.')
                && ! str_starts_with($routeName, 'staff.torrents.')
                && ! str_starts_with($routeName, 'api.moderation.uploads.')
            ) {
                return;
            }

            $user = $request->user();
            $action = match (true) {
                str_starts_with($routeName, 'torrents.show'),
                str_starts_with($routeName, 'api.torrents.show') => 'torrent.access.denied_details',
                str_starts_with($routeName, 'torrents.download'),
                str_starts_with($routeName, 'api.torrents.download') => 'torrent.access.denied_download',
                str_starts_with($routeName, 'staff.torrents.'),
                str_starts_with($routeName, 'api.moderation.uploads.') => 'torrent.moderation.unauthorized',
                default => 'torrent.access.denied',
            };

            $torrentRouteParam = $request->route('torrent');
            $torrentReference = $torrentRouteParam instanceof \App\Models\Torrent
                ? $torrentRouteParam->getKey()
                : (is_scalar($torrentRouteParam) ? (string) $torrentRouteParam : null);

            SecurityAuditLog::logAndWarn(
                $user instanceof User ? $user : null,
                $action,
                [
                    'route' => $routeName,
                    'torrent' => $torrentReference,
                    'message' => $exception->getMessage(),
                ]
            );
        });
    })
    ->create();
