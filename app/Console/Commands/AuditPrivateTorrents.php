<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Torrent;
use App\Services\BencodeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;

final class AuditPrivateTorrents extends Command
{
    protected $signature = 'tracker:audit-private';

    protected $description = 'Report non-private and unreadable torrent IDs without changing files or records';

    public function handle(BencodeService $codec): int
    {
        $disk = Storage::disk((string) config('upload.torrents.disk', 'torrents'));
        $checked = $unsafe = $unreadable = 0;
        foreach (Torrent::query()->lazyById(200) as $torrent) {
            $checked++;
            try {
                $payload = $disk->get($torrent->torrentStoragePath());
                $data = $payload === null ? null : $codec->decode($payload);
            } catch (FilesystemException|InvalidArgumentException) {
                $data = null;
            }

            if (! is_array($data) || ! is_array($data['info'] ?? null)) {
                $this->line('Unreadable: '.$torrent->id);
                $unreadable++;
            } elseif (($data['info']['private'] ?? null) !== 1) {
                $this->line('Non-private: '.$torrent->id);
                $unsafe++;
            }
        }

        $this->line("Checked {$checked}, non-private {$unsafe}, unreadable {$unreadable}");

        return self::SUCCESS;
    }
}
