<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sysop;

use App\Models\Torrent;
use App\Models\User;
use App\Services\Logging\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AccessController
{
    public function __invoke(Request $request, AuditLogger $audit): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isSysop(), 403);
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:user,torrent'],
            'operation' => ['required', 'in:ban,unban,disable,enable'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(static function () use ($audit, $data): void {
            $user = $data['kind'] === 'user';
            $target = $user
                ? User::query()->lockForUpdate()->findOrFail((int) $data['id'])
                : Torrent::query()->lockForUpdate()->findOrFail((int) $data['id']);
            abort_if($target instanceof User && $target->isSysop(), 403);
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
        });

        return back()->with('access_result', ucfirst($data['kind']).' #'.$data['id'].' updated.');
    }
}
