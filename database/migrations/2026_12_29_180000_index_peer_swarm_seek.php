<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('peers', function (Blueprint $table): void {
            $table->index(['torrent_id', 'id'], 'peers_swarm_seek_idx');
            $table->index(['last_announce_at', 'id'], 'peers_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::table('peers', function (Blueprint $table): void {
            $table->dropIndex('peers_swarm_seek_idx');
            $table->dropIndex('peers_expiry_idx');
        });
    }
};
