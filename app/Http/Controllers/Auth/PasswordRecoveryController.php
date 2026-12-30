<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Throwable;

final class PasswordRecoveryController
{
    public function form(?string $token = null): Response
    {
        return response()->view('auth.password-recovery', ['token' => $token])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        ResetPassword::createUrlUsing(static fn ($user, string $token): string => rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $token], false));

        try {
            Password::sendResetLink(['email' => Str::lower($data['email'])]);
        } catch (Throwable $exception) {
            logger()->error('Password recovery delivery failed', ['exception_type' => $exception::class]);
        }

        return redirect()->route('password.request')->with('status', 'If an account exists, we will send a reset link.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);
        $data['email'] = Str::lower($data['email']);
        $status = Password::reset($data, static function (User $user, string $password): void {
            $user->password = $password;
            $user->setRememberToken(Str::random(60));
            $user->save();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'The reset link is invalid or expired.']);
        }

        return redirect()->route('login')->with('status', 'Password updated. Sign in with your new password.');
    }
}
