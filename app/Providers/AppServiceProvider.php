<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Services\Hnr\HnrSettings;
use App\Services\Metadata\ExternalMetadataConfig;
use App\Services\Metadata\ExternalMetadataEnricher;
use App\Services\Metadata\ExternalMetadataEnrichmentService;
use App\Services\Metadata\Providers\ImdbMetadataProvider;
use App\Services\Metadata\Providers\MusicBrainzMetadataProvider;
use App\Services\Metadata\Providers\OpenLibraryMetadataProvider;
use App\Services\Metadata\Providers\TmdbMetadataProvider;
use App\Services\Metadata\Providers\TraktMetadataProvider;
use App\Services\Metadata\Providers\TvmazeMetadataProvider;
use App\Services\Operations\OperationsTelemetry;
use App\Services\PermissionService;
use App\Services\Torrents\TorrentFollowNavigationBadge;
use App\Services\Torrents\UploadPreflightContextBuilder;
use App\Services\Torrents\UploadPreflightContextBuilderContract;
use App\Support\Security\LoginThrottleKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();

        $this->app->singleton(UploadPreflightContextBuilder::class, function ($app): UploadPreflightContextBuilder {
            return new UploadPreflightContextBuilder(
                $app->make(\App\Services\BencodeService::class),
                $app->make(\App\Services\Torrents\TorrentMetadataExtractor::class),
                $app->make(\App\Services\Torrents\UploadReleaseAdvisor::class),
                $app->make(ExternalMetadataConfig::class),
                $app->make(ExternalMetadataEnrichmentService::class),
                $this->externalMetadataProviders($app),
            );
        });

        $this->app->bind(
            UploadPreflightContextBuilderContract::class,
            fn ($app): UploadPreflightContextBuilder => $app->make(UploadPreflightContextBuilder::class),
        );

        $this->app->bind(ExternalMetadataEnricher::class, function ($app): ExternalMetadataEnricher {
            return new ExternalMetadataEnricher(
                $app->make(ExternalMetadataConfig::class),
                $this->externalMetadataProviders($app),
            );
        });
    }

    /**
     * @return list<\App\Services\Metadata\Contracts\ExternalMetadataProvider>
     */
    private function externalMetadataProviders($app): array
    {
        return [
            $app->make(TmdbMetadataProvider::class),
            $app->make(TraktMetadataProvider::class),
            $app->make(ImdbMetadataProvider::class),
            $app->make(OpenLibraryMetadataProvider::class),
            $app->make(MusicBrainzMetadataProvider::class),
            $app->make(TvmazeMetadataProvider::class),
        ];
    }

    public function boot(): void
    {
        $this->registerSchedulerTelemetry();

        // Separate bucket from the ordinary admin throttle. Viewing operations
        // must not consume the allowance for explicitly requested write probes.
        RateLimiter::for('sysop-operations-diagnostics', static function (Request $request): Limit {
            return Limit::perMinute(3)->by('sysop-operations-diagnostics:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('torrent-download', static function (Request $request): Limit {
            [$maxAttempts, $decayMinutes] = array_pad(
                array_map('intval', explode(',', (string) config('security.rate_limits.torrent_download', '45,1'), 2)),
                2,
                1
            );

            return Limit::perMinutes(max($decayMinutes, 1), max($maxAttempts, 1))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        if (app()->environment('production')) {
            config(['app.debug' => false]);
        }

        config([
            'session.secure' => config('session.secure', app()->environment('production')),
            'session.http_only' => config('session.http_only', true),
            'session.same_site' => config('session.same_site', 'strict'),
        ]);

        $this->registerAuthRateLimiters();
        $this->registerTorrentRateLimiters();

        View::composer('layouts.app', function ($view): void {
            $user = Auth::user();

            $isAuthenticatedUser = $user instanceof User;

            if ($isAuthenticatedUser === false || ! PermissionService::allow($user, 'torrent.browse')) {
                $view->with('followNavNewCount', 0);

                return;
            }

            $badge = app(TorrentFollowNavigationBadge::class);

            $view->with(
                'followNavNewCount',
                $badge->unseenCountFor($user)
            );
        });
    }

    private function registerAuthRateLimiters(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            [$maxAttempts, $decayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.login', '5,1')
            );
            [$accountMaxAttempts, $accountDecayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.login_account', '20,60')
            );
            [$ipMaxAttempts, $ipDecayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.login_ip', '100,60')
            );
            $email = $this->normalizedEmail($request);
            $ip = (string) $request->ip();
            $throttledResponse = function (Request $request, array $headers): \Symfony\Component\HttpFoundation\Response {
                SecurityAuditLog::logAndWarn(null, 'auth.login.throttled', [
                    'email' => $this->normalizedEmail($request),
                    'ip' => $request->ip(),
                ]);

                return response('Too Many Attempts.', 429, $headers);
            };

            return [
                Limit::perMinutes($decayMinutes, $maxAttempts)
                    ->by(LoginThrottleKey::from($email, $ip))
                    ->response($throttledResponse),
                Limit::perMinutes($accountDecayMinutes, $accountMaxAttempts)
                    ->by(LoginThrottleKey::forAccount($email))
                    ->response($throttledResponse),
                Limit::perMinutes($ipDecayMinutes, $ipMaxAttempts)
                    ->by(LoginThrottleKey::forIp($ip))
                    ->response($throttledResponse),
            ];
        });

        RateLimiter::for('admin-two-factor', function (Request $request): array {
            [$maxAttempts, $decayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.admin_two_factor', '5,1')
            );
            [$accountMaxAttempts, $accountDecayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.admin_two_factor_account', '20,60')
            );
            [$ipMaxAttempts, $ipDecayMinutes] = $this->rateLimitConfig(
                (string) config('security.rate_limits.admin_two_factor_ip', '100,60')
            );
            $pendingUserId = (string) $request->session()->get(
                'auth.admin_two_factor.pending_user_id',
                'guest'
            );
            $ip = (string) $request->ip();

            return [
                Limit::perMinutes($decayMinutes, $maxAttempts)
                    ->by(sprintf('admin-two-factor:%s:%s', $pendingUserId, $ip)),
                Limit::perMinutes($accountDecayMinutes, $accountMaxAttempts)
                    ->by(sprintf('admin-two-factor-account:%s', $pendingUserId)),
                Limit::perMinutes($ipDecayMinutes, $ipMaxAttempts)
                    ->by(sprintf('admin-two-factor-ip:%s', $ip)),
            ];
        });
    }

    private function registerSchedulerTelemetry(): void
    {
        Event::listen(ScheduledTaskStarting::class, static function (ScheduledTaskStarting $event): void {
            $command = (string) $event->task->command;
            if (self::scheduledHnrEnabled($command)) {
                app(OperationsTelemetry::class)->job('hnr:evaluate.enabled', 'started');
            }

            $key = self::monitoredTaskKey($command);
            if (is_string($key)) {
                app(OperationsTelemetry::class)->job($key, 'started');
            }
        });

        Event::listen(ScheduledTaskFinished::class, static function (ScheduledTaskFinished $event): void {
            $command = (string) $event->task->command;
            $exitCode = $event->task->exitCode ?? 0;

            // HnR is instrumented at the scheduler boundary instead of
            // modifying its existing evaluation command. A disabled zero-exit
            // no-op must not be recorded as an enabled review.
            if (self::scheduledHnrEnabled($command)) {
                app(OperationsTelemetry::class)->job(
                    'hnr:evaluate.enabled',
                    $exitCode === 0 ? 'succeeded' : 'failed',
                    $exitCode === 0 ? (int) round($event->runtime * 1000) : null,
                    $exitCode === 0 ? null : 'Scheduled HnR evaluation exited with nonzero status',
                );
            }

            $key = self::monitoredTaskKey($command);
            if (is_string($key)) {
                if ($exitCode === 0) {
                    app(OperationsTelemetry::class)->job($key, 'succeeded', (int) round($event->runtime * 1000));
                } else {
                    app(OperationsTelemetry::class)->job($key, 'failed', null, 'Scheduled command exited with nonzero status');
                }
            }
        });

        Event::listen(ScheduledTaskFailed::class, static function (ScheduledTaskFailed $event): void {
            $command = (string) $event->task->command;
            if (self::scheduledHnrEnabled($command)) {
                app(OperationsTelemetry::class)->job('hnr:evaluate.enabled', 'failed', null, 'Scheduled HnR evaluation failed');
            }

            $key = self::monitoredTaskKey($command);
            if (is_string($key)) {
                app(OperationsTelemetry::class)->job($key, 'failed', null, 'Scheduled command exited with error');
            }
        });
    }

    /**
     * Scheduler telemetry must not fail the remaining scheduled tasks when
     * HnR settings storage is unavailable. Unknown policy means no evidence.
     */
    private static function scheduledHnrEnabled(string $command): bool
    {
        if (str_contains($command, 'hnr:evaluate') === false) {
            return false;
        }

        try {
            return app(HnrSettings::class)->enabled();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function monitoredTaskKey(string $command): ?string
    {
        // HnR uses explicit enabled-only scheduler telemetry above.
        // Its disabled zero-exit no-op must never count as a review.
        foreach (['tracker:prune-ghost-peers', 'ops:monitor'] as $key) {
            if (str_contains($command, $key)) {
                return $key;
            }
        }

        return null;
    }

    private function registerTorrentRateLimiters(): void
    {
        foreach (['announce', 'scrape'] as $endpoint) {
            RateLimiter::for('tracker-'.$endpoint, static function (Request $request) use ($endpoint): Limit {
                return Limit::perMinute(max(1, (int) config('tracker.'.$endpoint.'_per_minute')))
                    ->by($endpoint.':'.$request->ip())
                    ->response(static function (Request $request, array $headers) {
                        return response('d14:failure reason17:Too many requestse', 429, $headers + [
                            'Content-Type' => 'text/plain',
                            'Cache-Control' => 'no-store',
                        ]);
                    });
            });
        }

        // Live Browse requests need their own allowance, independent of API and
        // generic web throttles. The 400 ms debounce permits up to 150/minute.
        RateLimiter::for('torrent-browse-web', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config('security.rate_limits.torrent_browse_web', '180,1'),
                $request,
                'torrent-browse-web'
            );
        });

        RateLimiter::for('torrent-browse', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config('security.rate_limits.torrent_browse', '60,1'),
                $request,
                'torrent-browse'
            );
        });

        RateLimiter::for('torrent-details', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config('security.rate_limits.torrent_details', '90,1'),
                $request,
                'torrent-details'
            );
        });

        RateLimiter::for('torrent-download', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config('security.rate_limits.torrent_download', '45,1'),
                $request,
                'torrent-download'
            );
        });

        RateLimiter::for('torrent-upload', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config('security.rate_limits.torrent_upload', '10,60'),
                $request,
                'torrent-upload'
            );
        });

        RateLimiter::for('torrent-moderation', function (Request $request): Limit {
            return $this->limitFromConfig(
                (string) config(
                    'security.rate_limits.torrent_moderation',
                    config('security.rate_limits.moderation', '60,1')
                ),
                $request,
                'torrent-moderation'
            );
        });
    }

    private function limitFromConfig(string $value, Request $request, string $prefix): Limit
    {
        [$maxAttempts, $decayMinutes] = $this->rateLimitConfig($value);

        $key = $request->user()?->id
            ? sprintf('%s:user:%s', $prefix, (string) $request->user()->id)
            : sprintf('%s:ip:%s', $prefix, (string) $request->ip());

        return Limit::perMinutes($decayMinutes, $maxAttempts)->by($key);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function rateLimitConfig(string $value): array
    {
        [$maxAttempts, $decayMinutes] = array_pad(
            array_map('intval', explode(',', $value, 2)),
            2,
            1
        );

        return [max(1, $maxAttempts), max(1, $decayMinutes)];
    }

    private function normalizedEmail(Request $request): string
    {
        return mb_strtolower((string) $request->input('email', ''));
    }
}
