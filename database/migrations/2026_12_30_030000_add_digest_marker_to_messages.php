<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', static function (Blueprint $table): void {
            $table->timestamp('digest_queued_at')->nullable();
            $table->index(['digest_queued_at', 'read_at', 'id'], 'messages_digest_scan');
        });
    }

    public function down(): void
    {
        Schema::table('messages', static function (Blueprint $table): void {
            $table->dropIndex('messages_digest_scan');
            $table->dropColumn('digest_queued_at');
        });
    }
};
