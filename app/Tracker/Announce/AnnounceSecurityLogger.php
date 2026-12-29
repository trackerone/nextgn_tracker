<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class AnnounceSecurityLogger
{
    public function logInvalidPasskey(Request $request): void
    {
        $this->log(
            request: $request,
            user: null,
            eventType: 'tracker.invalid_passkey',
            severity: 'low',
            message: 'Invalid passkey used during announce attempt',
            context: [],
        );
    }

    public function log(
        Request $request,
        ?User $user,
        string $eventType,
        string $severity,
        string $message,
        array $context,
    ): void {
        try {
            SecurityEvent::query()->create([
                'user_id' => $user?->getKey(),
                'ip_address' => (string) ($request->ip() ?? '0.0.0.0'),
                'user_agent' => mb_scrub(mb_strcut((string) $request->userAgent(), 0, 255, 'UTF-8'), 'UTF-8'),
                'event_type' => $eventType,
                'severity' => $severity,
                'message' => $message,
                'context' => $context,
            ]);
        } catch (\Throwable $error) {
            rescue(static fn () => Log::warning('Tracker security event write failed', [
                'event_type' => $eventType,
                'exception_class' => $error::class,
            ]), null, false);
        }
    }
}
