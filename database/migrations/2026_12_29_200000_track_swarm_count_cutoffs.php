<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('torrents', function (Blueprint $table): void {
            $table->bigInteger('swarm_cutoff')->nullable();
            $table->bigInteger('swarm_recounted_at')->nullable();
            $table->unsignedInteger('swarm_timeout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('torrents', function (Blueprint $table): void {
            $table->dropColumn(['swarm_cutoff', 'swarm_recounted_at', 'swarm_timeout']);
        });
    }
};
