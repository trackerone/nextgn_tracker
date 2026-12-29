<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Models\User;
use Illuminate\Http\Request;

final class AnnounceClientGuard
{
    public function __construct(private readonly AnnounceSecurityLogger $securityLogger) {}

    public function ensureAllowed(Request $request, User $user): ?AnnounceResult
    {
        $userAgent = (string) ($request->userAgent() ?? '');
        $patterns = config('tracker_clients.banned_clients', []);
        if ($userAgent === '' || ! array_any($patterns, static fn (string $pattern): bool => preg_match($pattern, $userAgent) === 1)) {
            return null;
        }

        $this->securityLogger->log(
            request: $request,
            user: $user,
            eventType: 'tracker.client_banned',
            severity: 'high',
            message: 'Banned client attempted announce',
            context: [],
        );

        return AnnounceResult::failure(__('tracker.banned_client'));
    }
}
