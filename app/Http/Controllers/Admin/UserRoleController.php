<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserRoleController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'permission:users.assign_role']);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);
        abort_if($actor->is($user), 403, 'Users cannot change their own role.');

        $data = $request->validate([
            'role' => ['required', Rule::in(User::ROLES)],
            'audit_reason' => ['required', 'string', 'max:1000'],
        ]);

        $auditReason = trim((string) $data['audit_reason']);

        if ($auditReason === '') {
            throw ValidationException::withMessages([
                'audit_reason' => 'The audit reason field is required.',
            ]);
        }

        PermissionService::assign($actor, $user, (string) $data['role'], $auditReason);

        return redirect()->back()->with('status', 'Role updated.');
    }
}
