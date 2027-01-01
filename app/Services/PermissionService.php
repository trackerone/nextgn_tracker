<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Services\Logging\AuditLogger;
use App\Services\Moderation\TorrentModerationDelegation;
use App\Services\Settings\SiteSettingsRepository;
use App\Support\Roles\RoleLevel;
use Illuminate\Support\Facades\DB;

final class PermissionService
{
    public const MANAGED_FEATURES = [
        'forum' => 'forum.access',
        'forum_post' => 'forum.post',
        'forum_create' => 'forum.create',
        'forum_lock_pin' => 'forum.lock_pin',
        'forum_moderate' => 'forum.moderate',
        'forum_delete_topic' => 'forum.delete_topic',
        'comment_post' => 'comment.post',
        'comment_delete' => 'comment.delete',
        'browse' => 'torrent.browse',
        'download' => 'torrent.download',
        'tracker_access' => 'tracker.access',
        'upload' => 'torrent.upload',
        'torrent_own' => 'torrent.own',
        'rss' => 'rss.access',
        'watch' => 'watch.access',
        'account_access' => 'account.access',
        'profile_view' => 'profile.view',
        'messages' => 'messages.access',
        'api_access' => 'api.access',
        'users_manage' => 'users.manage',
        'users_rename_admin' => 'users.rename_admin',
        'users_assign_role' => 'users.assign_role',
        'users_access' => 'users.access',
        'invites_own' => 'invites.own',
        'invitations' => 'invites.create',
        'invites_manage' => 'invites.manage',
        'invites_revoke_any' => 'invites.revoke_any',
        'moderation_view' => 'moderation.view',
        'moderation_approve' => 'moderation.approve',
        'moderation_reject' => 'moderation.reject',
        'torrent_edit' => 'torrent.edit',
        'torrent_delete' => 'torrent.delete',
        'torrent_block' => 'torrent.block',
        'torrent_hidden' => 'torrent.hidden',
        'torrent_banned_announce' => 'torrent.banned_announce',
        'feedback_manage' => 'feedback.manage',
        'admin_access' => 'admin.access',
        'admin_logs' => 'admin.logs',
        'admin_catalog' => 'admin.catalog',
        'admin_metadata' => 'admin.metadata',
        'admin_ratio' => 'admin.ratio',
        'admin_credits' => 'admin.credits',
        'admin_hnr' => 'admin.hnr',
        'admin_registration' => 'admin.registration',
        'system_settings' => 'system.settings',
        'system_operations' => 'system.operations',
        'system_lockdown' => 'system.lockdown',
        'ratio_exempt' => 'ratio.exempt',
        'hnr_exempt' => 'hnr.exempt',
    ];

    public const FEATURE_LABELS = [
        'forum' => 'Read forums',
        'forum_post' => 'Start topics and reply',
        'forum_create' => 'Create forums',
        'forum_lock_pin' => 'Lock and pin topics',
        'forum_moderate' => 'Moderate posts and topics',
        'forum_delete_topic' => 'Delete topics',
        'comment_post' => 'Post comments',
        'comment_delete' => 'Delete comments',
        'browse' => 'Browse releases',
        'download' => 'Download torrents',
        'tracker_access' => 'Use announce and scrape',
        'upload' => 'Upload releases',
        'torrent_own' => 'Manage own uploads',
        'rss' => 'Use RSS feeds',
        'watch' => 'Follow releases and save alerts',
        'account_access' => 'Access account and home',
        'profile_view' => 'View profiles and contacts',
        'messages' => 'Send and read private messages',
        'api_access' => 'Use personal API keys',
        'users_manage' => 'Manage users',
        'users_rename_admin' => 'Rename administrators',
        'users_assign_role' => 'Assign roles',
        'users_access' => 'Ban or disable accounts',
        'invites_own' => 'Manage own invitations',
        'invitations' => 'Issue invitations',
        'invites_manage' => 'Manage invitations',
        'invites_revoke_any' => 'Revoke any invitation',
        'moderation_view' => 'View review queue',
        'moderation_approve' => 'Approve uploads',
        'moderation_reject' => 'Reject uploads',
        'torrent_edit' => 'Edit published releases',
        'torrent_delete' => 'Soft-delete releases',
        'torrent_block' => 'Block releases',
        'torrent_hidden' => 'View hidden releases',
        'torrent_banned_announce' => 'Announce banned releases',
        'feedback_manage' => 'Manage alpha feedback',
        'admin_access' => 'Open administration',
        'admin_logs' => 'Read audit and security logs',
        'admin_catalog' => 'Manage categories and uploads',
        'admin_metadata' => 'Manage metadata providers',
        'admin_ratio' => 'Configure ratios',
        'admin_credits' => 'Manage credits and tenure',
        'admin_hnr' => 'Manage HnR',
        'admin_registration' => 'Configure registration',
        'system_settings' => 'Change site settings',
        'system_operations' => 'Manage operations and jobs',
        'system_lockdown' => 'Access during lockdown',
        'ratio_exempt' => 'Bypass minimum ratio',
        'hnr_exempt' => 'Exempt from HnR',
    ];

    public const GROUPS = [
        'Forum & comments' => ['forum', 'forum_post', 'forum_create', 'forum_lock_pin', 'forum_moderate', 'forum_delete_topic', 'comment_post', 'comment_delete'],
        'Torrents & tracker' => ['browse', 'download', 'tracker_access', 'upload', 'torrent_own', 'rss', 'watch'],
        'Accounts & users' => ['account_access', 'profile_view', 'messages', 'api_access', 'users_manage', 'users_rename_admin', 'users_assign_role', 'users_access'],
        'Invites' => ['invites_own', 'invitations', 'invites_manage', 'invites_revoke_any'],
        'Moderation' => ['moderation_view', 'moderation_approve', 'moderation_reject', 'torrent_edit', 'torrent_delete', 'torrent_block', 'torrent_hidden', 'torrent_banned_announce', 'feedback_manage'],
        'Administration' => ['admin_access', 'admin_logs', 'admin_catalog', 'admin_metadata', 'admin_ratio', 'admin_credits', 'admin_hnr', 'admin_registration'],
        'System' => ['system_settings', 'system_operations', 'system_lockdown', 'ratio_exempt', 'hnr_exempt'],
    ];

    /** @var list<string> */
    public const EDITABLE_ROLES = [
        'newbie',
        'user',
        'power_user',
        'uploader',
        'moderator',
        'admin',
    ];

    public static function allow(?User $user, string $permission, mixed $context = null): bool
    {
        return self::check($user, $permission);
    }

    /** @param  array<string, bool>|null  $snapshot */
    private static function check(?User $user, string $permission, ?array $snapshot = null): bool
    {
        if ($user === null || $user->isBanned() || $user->isDisabled()) {
            return false;
        }

        if ($user->resolveRoleIdentifier() === null) {
            return false;
        }
        if ($permission === 'permissions.manage') {
            return $user->isSysop();
        }

        // A dependent feature cannot re-grant access to catalog content
        // or torrent payloads denied by its underlying permission.
        foreach (match ($permission) {
            'torrent.download' => ['torrent.browse'],
            'rss.access', 'watch.access' => ['torrent.browse', 'torrent.download'],
            default => [],
        } as $requiredPermission) {
            if (! self::check($user, $requiredPermission, $snapshot)) {
                return false;
            }
        }

        $role = self::roleForUser($user);

        if (in_array($permission, self::MANAGED_FEATURES, true)) {
            // The emergency sysop control plane cannot lock itself out.
            if ($role === 'sysop') {
                return true;
            }

            if ($snapshot !== null) {
                return $snapshot[$permission] ?? false;
            }

            $override = DB::table('user_permission_overrides')
                ->where('user_id', $user->getKey())
                ->where('permission', $permission)
                ->value('allowed');

            if ($override !== null) {
                return (bool) $override;
            }

            // Individual queue decisions include the minimum view access.
            // An explicit view denial above takes priority.
            if ($permission === 'moderation.view' && DB::table('user_permission_overrides')
                ->where('user_id', $user->getKey())
                ->whereIn('permission', ['moderation.approve', 'moderation.reject'])
                ->where('allowed', true)->exists()) {
                return true;
            }

            return self::permissionsForRole($role)[$permission] ?? false;
        }

        return false;
    }

    public static function requiresAdminTwoFactor(User $user): bool
    {
        // Preserve the security floor even if an administrator loses a permission.
        if ($user->isAdmin()) {
            return true;
        }

        $sensitive = ['users.manage', 'users.rename_admin', 'users.assign_role', 'users.access',
            'torrent.block', 'invites.revoke_any', 'system.operations', 'system.settings', 'system.lockdown'];
        foreach (self::MANAGED_FEATURES as $key) {
            if (str_starts_with($key, 'admin.')) {
                $sensitive[] = $key;
            }
        }

        $overrides = DB::table('user_permission_overrides')->where('user_id', $user->getKey())
            ->whereIn('permission', $sensitive)->pluck('allowed', 'permission');
        $role = self::permissionsForRole(self::roleForUser($user));
        foreach ($sensitive as $key) {
            if ($overrides[$key] ?? $role[$key] ?? false) {
                return true;
            }
        }

        return false;
    }

    public static function roleForUser(User $user): string
    {
        return $user->resolveRoleIdentifier() ?? 'newbie';
    }

    /**
     * @return array<string, bool>
     */
    public static function permissionsForRole(string $role): array
    {
        if ($role === 'sysop') {
            return array_fill_keys([...array_values(self::MANAGED_FEATURES), 'permissions.manage'], true);
        }

        if (! in_array($role, self::EDITABLE_ROLES, true)) {
            return array_fill_keys([...array_values(self::MANAGED_FEATURES), 'permissions.manage'], false);
        }

        /** @var array<string, list<string>> $defaults */
        $defaults = config('security.role_permissions', []);
        $configured = app(SiteSettingsRepository::class)->getJson('access.roles.'.$role);
        $result = ['permissions.manage' => false];

        foreach (self::MANAGED_FEATURES as $permission) {
            $value = $configured[$permission] ?? null;
            $result[$permission] = is_bool($value)
                ? $value
                : in_array($permission, $defaults[$role] ?? [], true);
        }

        return $result;
    }

    public static function outranks(User $actor, User $target): bool
    {
        return ! $actor->is($target) && $actor->roleLevel() > $target->roleLevel();
    }

    /** @return array<int, string> */
    public static function assignableRoles(User $actor, User $target): array
    {
        if (! $actor->isAdmin() || $actor->is($target) || ! self::allow($actor, 'users.assign_role')) {
            return [];
        }
        if ($actor->isSysop()) {
            return User::ROLES;
        }

        return self::outranks($actor, $target)
            ? array_filter(User::ROLES, static fn (string $role): bool => RoleLevel::forSlug($role) < RoleLevel::ADMIN_LEVEL)
            : [];
    }

    /** @return array<string, string> */
    public static function editableFeatures(User $actor, User $target): array
    {
        if (! $actor->isAdmin() || ! self::outranks($actor, $target) || ! self::allow($actor, 'users.manage')) {
            return [];
        }
        if ($actor->isSysop()) {
            return self::MANAGED_FEATURES;
        }

        // One snapshot per decision, never cached across requests or writes.
        $overrides = DB::table('user_permission_overrides')->where('user_id', $actor->id)
            ->pluck('allowed', 'permission')->map(static fn ($value): bool => (bool) $value)->all();
        if (($overrides['moderation.approve'] ?? false) || ($overrides['moderation.reject'] ?? false)) {
            $overrides['moderation.view'] ??= true;
        }
        $snapshot = $overrides + self::permissionsForRole(self::roleForUser($actor));

        // Missing provenance is protected, including denials predating this migration.
        $protected = DB::table('user_permission_overrides')->where('user_id', $target->id)
            ->where('allowed', false)
            ->where(static fn ($query) => $query->where('sysop_protected', true)->orWhereNull('set_by_user_id'))
            ->pluck('permission')->all();

        return array_filter(self::MANAGED_FEATURES, static fn (string $permission): bool => ! in_array($permission, $protected, true)
            && ! in_array($permission, ['users.assign_role', 'users.access', 'users.manage'], true)
            && ! str_starts_with($permission, 'admin.') && ! str_starts_with($permission, 'system.')
            && self::check($actor, $permission, $snapshot));
    }

    public static function assign(User $actor, User $target, string $role, string $reason): void
    {
        $reason = trim($reason);
        abort_if($reason === '' || mb_strlen($reason) > 1000, 422);
        DB::transaction(static function () use ($actor, $target, $role, $reason): void {
            $operator = User::query()->lockForUpdate()->findOrFail($actor->id);
            $user = User::query()->lockForUpdate()->findOrFail($target->id);
            abort_unless(in_array($role, self::assignableRoles($operator, $user), true), 403);

            $before = $user->role;
            $revoked = [];
            $tasks = array_values(TorrentModerationDelegation::TASKS);
            if ($user->roleLevel() > RoleLevel::forSlug($role)) {
                $defaults = array_keys(array_filter(self::permissionsForRole($role)));
                $grants = DB::table('user_permission_overrides')
                    ->where('user_id', $user->id)->where('allowed', true)
                    ->whereNotIn('permission', $defaults);
                $revoked = $grants->pluck('permission')->all();
                $grants->delete();
            }

            $user->forceFill(['role' => $role])->save();
            app(AuditLogger::class)->log('user.role_changed', $user, [
                'actor_user_id' => $operator->id,
                'target_user_id' => $user->id,
                'old_role' => $before,
                'new_role' => $role,
                'revoked_permissions' => $revoked,
                'revoked_moderation_delegations' => count(array_intersect($tasks, $revoked)),
                'audit_reason' => $reason,
            ]);
        }, 3);
    }
}
