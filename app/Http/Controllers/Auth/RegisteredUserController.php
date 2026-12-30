<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invite;
use App\Models\User;
use App\Services\Settings\RegistrationPolicy;
use App\Services\Tracker\UserRatioBalance;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(Request $request, RegistrationPolicy $registration): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('torrents.index');
        }

        abort_unless($registration->allowsRegistration(), 404);

        return view('auth.register', ['registrationMode' => $registration->mode()]);
    }

    public function store(Request $request, RegistrationPolicy $registration): RedirectResponse
    {
        abort_unless($registration->allowsRegistration(), 403);

        $requiresInvite = $registration->requiresInvite();

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Password::defaults()],
            'invite_code' => [$requiresInvite ? 'required' : 'nullable', 'string'],
        ];

        $data = $request->validate($rules);

        /** @var User $user */
        $user = DB::transaction(function () use ($data, $requiresInvite): User {
            $invite = $this->resolveInviteForUpdate($data['invite_code'] ?? null, $requiresInvite);

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'invited_by_id' => $invite?->inviter_user_id,
            ]);

            if ($invite !== null) {
                $invite->increment('uses');
            }

            app(UserRatioBalance::class)->initializeForRegistration($user);

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        return redirect()->intended('/');
    }

    private function resolveInviteForUpdate(?string $code, bool $required): ?Invite
    {
        if (! $code) {
            if ($required) {
                throw ValidationException::withMessages([
                    'invite_code' => __('A valid invite is required.'),
                ]);
            }

            return null;
        }

        $invite = Invite::where('code', $code)->lockForUpdate()->first();

        if (! $invite) {
            throw ValidationException::withMessages([
                'invite_code' => __('Invalid invite code.'),
            ]);
        }

        if ($invite->inviter_user_id !== null) {
            $owner = User::query()->lockForUpdate()->find($invite->inviter_user_id);
            if (! $owner || $owner->isBanned() || $owner->isDisabled()) {
                throw ValidationException::withMessages(['invite_code' => __('Invalid invite code.')]);
            }
        }

        if ($invite->isExpired() || ! $invite->hasRemainingUses()) {
            throw ValidationException::withMessages([
                'invite_code' => __('Invite has expired or has no remaining uses.'),
            ]);
        }

        return $invite;
    }
}
