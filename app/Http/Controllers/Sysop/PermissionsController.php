<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sysop;

use App\Http\Controllers\Controller;
use App\Models\Invite;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Services\Logging\AuditLogger;
use App\Services\Moderation\TorrentModerationDelegation;
use App\Services\PermissionService;
use App\Services\Settings\RatioSettings;
use App\Services\Settings\RegistrationPolicy;
use App\Services\Settings\SettingsRegistry;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\UserRatioBalance;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PermissionsController extends Controller
{
    public function index(Request $request, RatioSettings $ratioSettings, UserRatioBalance $balances, RegistrationPolicy $registration, SiteSettingsRepository $settings): View
    {
        $matrix = [];
        foreach (PermissionService::EDITABLE_ROLES as $role) {
            $matrix[$role] = PermissionService::permissionsForRole($role);
        }

        $identifier = trim((string) $request->query('user', ''));
        $target = $identifier === ''
            ? null
            : (ctype_digit($identifier)
                ? User::query()->find((int) $identifier)
                : User::query()->where('email', $identifier)->first());

        $classOverrides = $settings->getMany(array_keys(SettingsRegistry::classThresholds()));

        return view('sysop.permissions.index', [
            'roles' => PermissionService::EDITABLE_ROLES,
            'registrationMode' => $registration->mode(),
            'ratioValues' => [
                'tenure_enabled' => [
                    'value' => $ratioSettings->tenureEnabled(),
                    'overridden' => array_key_exists('ratio.tenure_enabled', $classOverrides),
                ],
                'user_min_months' => [
                    'value' => $ratioSettings->userMinMonths(),
                    'overridden' => array_key_exists('ratio.user_min_months', $classOverrides),
                ],
                'power_user_min_months' => [
                    'value' => $ratioSettings->powerUserMinMonths(),
                    'overridden' => array_key_exists('ratio.power_user_min_months', $classOverrides),
                ],
                'elite_min_months' => [
                    'value' => $ratioSettings->eliteMinMonths(),
                    'overridden' => array_key_exists('ratio.elite_min_months', $classOverrides),
                ],
                'elite_min_ratio' => [
                    'value' => $ratioSettings->eliteMinRatio(),
                    'overridden' => array_key_exists('ratio.elite_min_ratio', $classOverrides),
                ],
                'power_user_min_ratio' => [
                    'value' => $ratioSettings->powerUserMinRatio(),
                    'overridden' => array_key_exists('ratio.power_user_min_ratio', $classOverrides),
                ],
                'power_user_min_downloaded' => [
                    'value' => $ratioSettings->powerUserMinDownloaded(),
                    'overridden' => array_key_exists('ratio.power_user_min_downloaded', $classOverrides),
                ],
                'user_min_ratio' => [
                    'value' => $ratioSettings->userMinRatio(),
                    'overridden' => array_key_exists('ratio.user_min_ratio', $classOverrides),
                ],
            ],
            'creditDefaults' => $balances->registrationDefaults(),
            'creditIdentifier' => $identifier,
            'promotion' => $settings->getJson('roles.newbie_promotion'),
            'creditTarget' => $target,
            'creditBalance' => $target instanceof User ? $balances->totals($target) : null,
            'invites' => Invite::query()->with('inviter')->latest('created_at')
                ->paginate(12, ['*'], 'invite_page')->withQueryString(),
            'moderationTasks' => TorrentModerationDelegation::TASKS,
            'features' => PermissionService::MANAGED_FEATURES,
            'groups' => PermissionService::GROUPS,
            'labels' => PermissionService::FEATURE_LABELS,
            'matrix' => $matrix,
            'overrides' => UserPermissionOverride::query()
                ->with('user:id,name,email')
                ->latest('updated_at')
                ->limit(40)
                ->get(),
        ]);
    }

    public function updateRole(
        Request $request,
        SiteSettingsRepository $settings,
        AuditLogger $audit,
    ): RedirectResponse {
        $rules = [
            'role' => ['required', Rule::in(PermissionService::EDITABLE_ROLES)],
            'audit_reason' => ['required', 'string', 'max:1000'],
            'permissions' => ['required', 'array:'.implode(',', array_keys(PermissionService::MANAGED_FEATURES))],
        ];
        foreach (PermissionService::MANAGED_FEATURES as $feature => $permission) {
            $rules['permissions.'.$feature] = ['sometimes', 'boolean'];
        }

        $validated = $request->validate($rules);
        $submitted = $validated['permissions'];
        if (array_diff(array_keys($submitted), array_keys(PermissionService::MANAGED_FEATURES)) !== []) {
            throw ValidationException::withMessages(['permissions' => 'Unknown permission supplied.']);
        }

        $reason = trim((string) $validated['audit_reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['audit_reason' => 'An audit reason is required.']);
        }

        $role = (string) $validated['role'];
        DB::transaction(function () use ($settings, $audit, $request, $role, $reason, $submitted): void {
            $before = PermissionService::permissionsForRole($role);
            $after = [];
            foreach (PermissionService::MANAGED_FEATURES as $feature => $permission) {
                $after[$permission] = array_key_exists($feature, $submitted)
                    ? (bool) $submitted[$feature]
                    : ($before[$permission] ?? false);
            }

            $settings->set('access.roles.'.$role, $after, 'json');
            $audit->log('sysop.permissions.role_updated', null, [
                'actor_user_id' => $request->user()?->id,
                'role' => $role,
                'previous' => $before,
                'values' => $after,
                'audit_reason' => $reason,
            ]);
        });

        return redirect()->route('sysop.permissions.index')->with('status', 'Role permissions saved. Changes take effect on the next request.');
    }

    public function updateUser(Request $request, AuditLogger $audit, ?User $user = null): RedirectResponse
    {
        if ($user !== null) {
            $request->merge(['user_identifier' => (string) $user->id]);
        }
        $validated = $request->validate([
            'user_identifier' => ['required', 'string', 'max:255'],
            'feature' => ['required', Rule::in(array_keys(PermissionService::MANAGED_FEATURES))],
            'state' => ['required', Rule::in(['inherit', 'allow', 'deny'])],
            'audit_reason' => ['required', 'string', 'max:1000'],
        ]);
        $reason = trim((string) $validated['audit_reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['audit_reason' => 'An audit reason is required.']);
        }

        $identifier = trim((string) $validated['user_identifier']);
        $target = ctype_digit($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->where('email', $identifier)->first();

        if ($target === null) {
            throw ValidationException::withMessages(['user_identifier' => 'User not found. Enter an account ID or email address.']);
        }

        abort_if(PermissionService::roleForUser($target) === 'sysop', 403);

        $permission = PermissionService::MANAGED_FEATURES[$validated['feature']];
        $state = $validated['state'];

        DB::transaction(function () use ($target, $permission, $state, $audit, $request, $reason): void {
            $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $target = User::query()->lockForUpdate()->findOrFail($target->id);
            abort_unless(in_array($permission, PermissionService::editableFeatures($actor, $target), true), 403);
            $before = UserPermissionOverride::query()
                ->where('user_id', $target->id)->where('permission', $permission)->first()?->allowed;

            if ($state === 'inherit') {
                UserPermissionOverride::query()
                    ->where('user_id', $target->getKey())
                    ->where('permission', $permission)
                    ->delete();
            } else {
                UserPermissionOverride::query()->updateOrCreate(
                    ['user_id' => $target->getKey(), 'permission' => $permission],
                    [
                        'allowed' => $state === 'allow',
                        'set_by_user_id' => $actor->id,
                        'sysop_protected' => $state === 'deny' && $actor->isSysop(),
                    ],
                );
            }

            $audit->log('sysop.permissions.user_updated', $target, [
                'actor_user_id' => $request->user()?->id,
                'target_user_id' => $target->getKey(),
                'permission' => $permission,
                'previous' => $before,
                'new_state' => $state,
                'audit_reason' => $reason,
            ]);
        });

        if ($user !== null) {
            return back();
        }

        return redirect()->route('sysop.permissions.index')->with('status', 'Individual permission updated.');
    }

    public function updateModerationDelegation(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'user_identifier' => ['required', 'string', 'max:255'],
            'task' => ['required', Rule::in(array_keys(TorrentModerationDelegation::TASKS))],
            'state' => ['required', Rule::in(['allow', 'inherit'])],
            'audit_reason' => ['required', 'string', 'max:1000'],
        ]);

        $reason = trim((string) $validated['audit_reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['audit_reason' => 'An audit reason is required.']);
        }

        $identifier = trim((string) $validated['user_identifier']);
        $target = ctype_digit($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->where('email', $identifier)->first();

        if ($target === null) {
            throw ValidationException::withMessages(['user_identifier' => 'User not found.']);
        }

        // Only non-staff members receive a narrowly scoped delegation. A
        // staff member's existing role authority cannot be changed here.
        abort_if($target->isStaff() || $target->isSysop(), 403);

        $permission = TorrentModerationDelegation::TASKS[$validated['task']];
        $state = (string) $validated['state'];

        DB::transaction(function () use ($target, $permission, $state, $audit, $request, $reason): void {
            $operator = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $target = User::query()->lockForUpdate()->findOrFail($target->id);
            abort_unless($operator->isSysop() && ! $target->isStaff(), 403);
            $previous = UserPermissionOverride::query()
                ->where('user_id', $target->getKey())
                ->where('permission', $permission)
                ->value('allowed');

            if ($state === 'inherit') {
                UserPermissionOverride::query()
                    ->where('user_id', $target->getKey())
                    ->where('permission', $permission)
                    ->delete();
            } else {
                UserPermissionOverride::query()->updateOrCreate(
                    ['user_id' => $target->getKey(), 'permission' => $permission],
                    ['allowed' => true, 'set_by_user_id' => $operator->id, 'sysop_protected' => false],
                );
            }

            $audit->log('sysop.permissions.moderation_delegation_updated', $target, [
                'actor_user_id' => $request->user()?->id,
                'target_user_id' => $target->getKey(),
                'permission' => $permission,
                'previous' => $previous === null ? null : (bool) $previous,
                'new_state' => $state,
                'audit_reason' => $reason,
            ]);
        });

        return redirect()->route('sysop.permissions.index')->with('status', 'Moderation delegation updated.');
    }

    public function promotion(Request $request, SiteSettingsRepository $settings, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->isSysop(), 403);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'upload_gb' => ['required', 'integer', 'min:0', 'max:8589934591'],
            'ratio' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:1000000'],
            'audit_reason' => ['required', 'string', 'max:1000'],
        ]);

        $limits = [
            'enabled' => $request->boolean('enabled'),
            'upload_gb' => (int) $data['upload_gb'],
            'ratio' => (float) $data['ratio'],
        ];
        DB::transaction(function () use ($settings, $audit, $limits, $data): void {
            $settings->set('roles.newbie_promotion', $limits, 'json');
            $audit->log('promotion.settings', null, $limits + ['audit_reason' => trim($data['audit_reason'])]);
        });

        return back();
    }

    public function releasePromotion(Request $request, User $user, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->isSysop(), 403);
        $data = $request->validate(['audit_reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($user, $data, $audit): void {
            $target = User::query()->whereKey($user->id)->where('role', User::ROLE_NEWBIE)
                ->where('promotion_blocked', true)->lockForUpdate()->firstOrFail();
            $target->forceFill(['promotion_blocked' => false])->save();
            $audit->log('promotion.released', $target, ['audit_reason' => trim($data['audit_reason'])]);
        });

        return back();
    }
}
