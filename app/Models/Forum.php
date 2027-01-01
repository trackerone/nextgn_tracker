<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\PermissionService;
use App\Support\Roles\RoleLevel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class Forum extends Model
{
    protected $fillable = ['name'];

    /** @return array<int, string> */
    private static function ranksFor(User $user): array
    {
        return array_filter(User::ROLES, static fn (string $role): bool => RoleLevel::forSlug($role) <= $user->roleLevel());
    }

    public function scopeReadableBy(Builder $query, User $user): Builder
    {
        if (! PermissionService::allow($user, 'forum.access')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static fn ($q) => $q->whereNull('min_read_role')
            ->orWhereIn('min_read_role', self::ranksFor($user)));
    }

    public function permits(User $user, bool $write = false): bool
    {
        $ranks = self::ranksFor($user);

        return PermissionService::allow($user, 'forum.access')
            && ($this->min_read_role === null || in_array($this->min_read_role, $ranks, true))
            && (! $write || $this->min_write_role === null || in_array($this->min_write_role, $ranks, true));
    }
}
