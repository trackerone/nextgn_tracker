<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Models\User;
use App\Services\PermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureFeaturePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if ($permissions === ['messages.access'] && $user instanceof User && $user->role === User::ROLE_NEWBIE) {
            abort_unless($request->routeIs('pm.index', 'pm.show', 'pm.messages.store')
                && Conversation::canOpenInbox($user), 403);

            return $next($request);
        }

        abort_unless(
            $user instanceof User && collect($permissions)->contains(static fn (string $key): bool => PermissionService::allow($user, $key)),
            403,
        );

        return $next($request);
    }
}
