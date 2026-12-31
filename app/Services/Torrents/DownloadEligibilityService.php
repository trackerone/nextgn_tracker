<?php

declare(strict_types=1);

namespace App\Services\Torrents;

use App\Models\Torrent;
use App\Models\User;

final class DownloadEligibilityService
{
    public function canDownload(User $user, Torrent $torrent): bool
    {
        return $this->decide($user, $torrent)->allowed;
    }

    public function decide(User $user, Torrent $torrent): DownloadEligibilityDecision
    {
        if ($torrent->isVisible()) {
            return DownloadEligibilityDecision::allow(DownloadEligibilityDecision::REASON_APPROVED_TORRENT);
        }

        if (\App\Services\PermissionService::allow($user, 'torrent.own') && (int) $torrent->user_id === (int) $user->getKey()) {
            return DownloadEligibilityDecision::allow(DownloadEligibilityDecision::REASON_UPLOADER_OWNERSHIP);
        }

        if (\App\Services\PermissionService::allow($user, 'torrent.hidden')) {
            return DownloadEligibilityDecision::allow(DownloadEligibilityDecision::REASON_STAFF_BYPASS);
        }

        return DownloadEligibilityDecision::deny(DownloadEligibilityDecision::REASON_NOT_ELIGIBLE);
    }
}
