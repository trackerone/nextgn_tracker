<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Logging\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

final class CreateSysop extends Command
{
    protected $signature = 'app:create-sysop';

    protected $description = 'Create the initial verified sysop from an interactive terminal';

    public function handle(AuditLogger $audit): int
    {
        if (! $this->input->isInteractive() || $this->installed()) {
            $this->error(__('installation.unavailable'));

            return self::FAILURE;
        }

        $name = trim((string) $this->ask(__('Name')));
        $email = strtolower(trim((string) $this->ask(__('Email'))));
        $password = (string) $this->secret(__('Password'), false);
        $confirmation = (string) $this->secret(__('Confirm password'), false);
        $validator = validator([
            'name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255', 'unique:users,name'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', 'min:12', Password::defaults()],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            return DB::transaction(function () use ($audit, $name, $email, $password): int {
                if ($this->installed()) {
                    return self::FAILURE;
                }
                $user = new User;
                $user->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'email_verified_at' => now(),
                    'role' => User::ROLE_SYSOP,
                    'installation_sysop' => true,
                ])->saveOrFail();
                $audit->log('user.sysop_created', $user, [
                    'new_role' => User::ROLE_SYSOP,
                    'audit_reason' => 'Initial interactive installation',
                ]);

                return self::SUCCESS;
            });
        } catch (UniqueConstraintViolationException) {
            $this->error(__('installation.unavailable'));

            return self::FAILURE;
        }
    }

    private function installed(): bool
    {
        return User::query()->where('role', User::ROLE_SYSOP)->orWhere('installation_sysop', true)->exists();
    }
}
