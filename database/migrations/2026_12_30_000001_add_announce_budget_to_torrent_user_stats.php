<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torrent_user_stats', static function (Blueprint $table): void {
            $table->json('announce_budget')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('torrent_user_stats', static function (Blueprint $table): void {
            $table->dropColumn('announce_budget');
        });
    }
};
