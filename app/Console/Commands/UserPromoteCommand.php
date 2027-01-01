<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AuthenticatesOperator;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class UserPromoteCommand extends Command
{
    use AuthenticatesOperator;

    protected $signature = 'user:promote {email : Email address of the user} {roleSlug : Role slug to promote the user to} {--reason=}';

    protected $description = 'Promote a user to the given role slug.';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $roleSlug = (string) $this->argument('roleSlug');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("User with email '{$email}' was not found.");

            return self::FAILURE;
        }

        $role = Role::query()->where('slug', $roleSlug)->first();

        if (! $role || ! in_array($roleSlug, User::ROLES, true)) {
            $this->error("Role with slug '{$roleSlug}' was not found.");

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            return self::FAILURE;
        }

        try {
            $actor = $this->authenticateOperator(__('Operator email'), 'users.assign_role');
            if (! $actor) {
                return self::FAILURE;
            }
            PermissionService::assign($actor, $user, $roleSlug, $reason);
        } catch (HttpExceptionInterface) {
            return self::FAILURE;
        } finally {
            Auth::forgetGuards();
        }

        $this->info("User '{$user->email}' promoted to role '{$role->name}' ({$role->slug}).");

        return self::SUCCESS;
    }
}
