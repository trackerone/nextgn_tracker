<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ChangeAccess;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TrackerAccess extends Command
{
    protected $signature = 'tracker:access {kind} {id} {operation} {--reason=}';

    protected $description = 'Sysop: ban, unban, disable or enable a user or torrent';

    public function handle(ChangeAccess $action): int
    {
        $email = strtolower(trim((string) $this->ask('Sysop email')));
        $key = 'tracker-access:'.hash('sha256', $email);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return self::FAILURE;
        }
        RateLimiter::hit($key, 300);

        try {
            if (! Auth::once(['email' => $email, 'password' => (string) $this->secret('Password')])) {
                return self::FAILURE;
            }
            $actor = Auth::user();
            if (! $actor instanceof User || ! \App\Services\PermissionService::allow($actor, $this->argument('kind') === 'user' ? 'users.access' : 'torrent.block') || $actor->isBanned() || $actor->isDisabled()) {
                return self::FAILURE;
            }
            if ($actor->hasEnabledTwoFactorAuthentication()) {
                $secret = Fortify::currentEncrypter()->decrypt((string) $actor->two_factor_secret);
                if (! app(TwoFactorAuthenticationProvider::class)->verify($secret, (string) $this->secret('Authenticator code'))) {
                    return self::FAILURE;
                }
            } elseif (config('security.admin_two_factor.required', true)) {
                $this->error('Set up two-factor authentication in the browser first.');

                return self::FAILURE;
            }

            RateLimiter::clear($key);
            $action->handle([
                'kind' => $this->argument('kind'), 'id' => $this->argument('id'),
                'operation' => $this->argument('operation'), 'reason' => trim((string) $this->option('reason')),
            ]);
            $this->info('Access change recorded.');

            return self::SUCCESS;
        } catch (ValidationException|HttpExceptionInterface) {
            $this->error('Invalid or protected target, action or reason.');

            return self::FAILURE;
        } finally {
            Auth::forgetGuards();
        }
    }
}
