<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Models\User;
use App\Services\Tracker\ClientValidator;
use Illuminate\Http\Request;

final class AnnounceClientGuard
{
    public function __construct(
        private readonly AnnounceSecurityLogger $securityLogger,
        private readonly ClientValidator $validator,
        private readonly TwentyByteParamDecoder $decoder,
    ) {}

    public function ensureAllowed(Request $request, User $user, AnnounceRequestData $data): ?AnnounceResult
    {
        if ($data->event === 'stopped') {
            return null;
        }

        $peerId = $this->decoder->decode($data->peerId);
        if ($peerId === null) {
            return AnnounceResult::failure(__('tracker.invalid_peer_id'));
        }

        if ($this->validator->validateClient($peerId, (string) $request->userAgent())->isAllowed) {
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
