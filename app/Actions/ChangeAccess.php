<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Torrent;
use App\Models\User;
use App\Services\Logging\AuditLogger;
use App\Services\PermissionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class ChangeAccess
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed> $input */
    public function handle(array $input): void
    {
        $actor = Auth::user();
        $audit = $this->audit;
        abort_unless($actor instanceof User && \App\Services\PermissionService::allow($actor, ($input['kind'] ?? '') === 'user' ? 'users.access' : 'torrent.block') && ! $actor->isDisabled() && ! $actor->isBanned(), 403);
        $data = validator($input, [
            'id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:user,torrent'],
            'operation' => ['required', 'in:ban,unban,disable,enable'],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        DB::transaction(static function () use ($audit, $data, $actor): void {
            $user = $data['kind'] === 'user';
            $target = $user
                ? User::query()->lockForUpdate()->findOrFail((int) $data['id'])
                : Torrent::query()->lockForUpdate()->findOrFail((int) $data['id']);
            if ($target instanceof User) {
                $operator = User::query()->lockForUpdate()->findOrFail($actor->id);
                abort_unless(PermissionService::allow($operator, 'users.access')
                    && PermissionService::outranks($operator, $target), 403);
            }
            $operation = $data['operation'];
            $field = match ($operation) {
                'ban', 'unban' => 'is_banned',
                default => $user ? 'is_disabled' : 'is_visible',
            };
            $before = (bool) $target->getAttribute($field);
            $after = $field === 'is_visible' ? $operation === 'enable' : in_array($operation, ['ban', 'disable'], true);
            if ($field === 'is_visible' && $after && $target instanceof Torrent) {
                abort_unless($target->isApproved() && ! $target->isBanned(), 409);
            }
            $target->setAttribute($field, $after)->save();
            $audit->log('access.'.$data['kind'].'.'.$operation, $target, [
                'reason' => $data['reason'], 'field' => $field, 'before' => $before, 'after' => $after,
            ]);
        }, 3);
    }
}
