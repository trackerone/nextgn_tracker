<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Invite;
use App\Models\User;
use App\Services\Logging\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RevokeInviteController
{
    public function __invoke(Request $request, Invite $invite, AuditLogger $audit): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        DB::transaction(static function () use ($actor, $invite, $audit): void {
            $locked = Invite::query()->lockForUpdate()->findOrFail($invite->getKey());
            abort_unless(\App\Services\PermissionService::allow($actor, 'invites.revoke_any') || (int) $locked->inviter_user_id === $actor->id, 403);
            if (! $locked->isExpired() && $locked->hasRemainingUses()) {
                $locked->update(['expires_at' => now()->subSecond()]);
                $audit->log('invite.revoked', $locked);
            }
        });

        return back()->with('status', 'Invitation revoked.');
    }
}
