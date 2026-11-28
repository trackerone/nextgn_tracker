<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\Torrent;
use App\Services\PermissionService;
use App\Services\Torrents\TorrentFollowNavigationBadge;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class HomeController extends Controller
{
    public function __invoke(Request $request, TorrentFollowNavigationBadge $followBadge): View
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $user->loadMissing('role');

        $canBrowse = PermissionService::allow($user, 'torrent.browse');
        $canUpload = PermissionService::allow($user, 'torrent.upload');

        // Home is a discovery entry point, not another forum, inbox or account page.
        $recentTorrents = $canBrowse
            ? Torrent::query()->visible()->with(['category', 'metadata'])
                ->orderByDesc('published_at')->orderByDesc('created_at')->limit(6)->get()
            : collect();

        $recentMetadata = $canBrowse ? TorrentMetadataView::mapByTorrentId($recentTorrents) : [];

        $myOpenUploads = $canUpload
            ? Torrent::query()->where('user_id', $user->getKey())->pending()->count()
            : 0;

        $pendingModerationCount = $user->isStaff()
            ? Torrent::query()->pending()->count()
            : null;

        return view('home', [
            'canBrowse' => $canBrowse,
            'recentTorrents' => $recentTorrents,
            'recentMetadata' => $recentMetadata,
            'followNewCount' => $canBrowse ? $followBadge->unseenCountFor($user) : 0,
            'myOpenUploads' => $myOpenUploads,
            'pendingModerationCount' => $pendingModerationCount,
        ]);
    }
}
