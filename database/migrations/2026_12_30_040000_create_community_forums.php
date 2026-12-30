<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forums', static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });
        $general = DB::table('forums')->insertGetId(['name' => 'General', 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('topics', static function (Blueprint $table): void {
            $table->foreignId('forum_id')->nullable()->constrained()->restrictOnDelete();
        });
        DB::table('topics')->whereNull('forum_id')->update(['forum_id' => $general]);
    }

    public function down(): void
    {
        Schema::table('topics', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('forum_id');
        });
        Schema::dropIfExists('forums');
    }
};
