<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

trait AuthenticatesOperator
{
    private function authenticateOperator(string $prompt, string $permission): ?User
    {
        $email = strtolower(trim((string) $this->ask($prompt)));
        $key = 'tracker-access:'.hash('sha256', $email);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return null;
        }
        RateLimiter::hit($key, 300);

        if (! Auth::once(['email' => $email, 'password' => (string) $this->secret('Password')])) {
            return null;
        }
        $actor = Auth::user();
        if (! $actor instanceof User || ! \App\Services\PermissionService::allow($actor, $permission) || $actor->isBanned() || $actor->isDisabled()) {
            return null;
        }
        if ($actor->hasEnabledTwoFactorAuthentication()) {
            $secret = Fortify::currentEncrypter()->decrypt((string) $actor->two_factor_secret);
            if (! app(TwoFactorAuthenticationProvider::class)->verify($secret, (string) $this->secret('Authenticator code'))) {
                return null;
            }
        } elseif (config('security.admin_two_factor.required', true)) {
            return null;
        }

        RateLimiter::clear($key);

        return $actor;
    }
}
