<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\PermissionService;
use App\Support\Security\AdminTwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LockdownModeMiddleware
{
    /**
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('security.lockdown', false)) {
            return $next($request);
        }

        $user = $request->user();
        $isAdmin = PermissionService::allow($user, 'system.lockdown');
        $routeIsLogin = $request->routeIs('login', 'login.*');
        $pathLooksLogin = $request->is('login', 'login/*');

        if ($routeIsLogin || $pathLooksLogin) {
            if ($user === null || $isAdmin) {
                return $next($request);
            }

            abort(503, 'Security lockdown active.');
        }

        // The challenge controller revalidates the pending admin and second factor.
        if ($user === null && $request->routeIs('admin-two-factor.challenge', 'admin-two-factor.challenge.store')
            && $request->hasSession() && $request->session()->has(AdminTwoFactorSession::PENDING_USER_ID)) {
            return $next($request);
        }

        if ($isAdmin) {
            return $next($request);
        }

        abort(503, 'Security lockdown active.');
    }
}
