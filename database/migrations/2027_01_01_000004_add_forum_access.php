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
        if (DB::table('forums')->whereRaw('LOWER(TRIM(name)) = ?', ['staff'])->exists()) {
            throw new RuntimeException(__('forum_access.staff_collision'));
        }

        Schema::table('forums', static function (Blueprint $table): void {
            $table->string('min_read_role', 32)->nullable();
            $table->string('min_write_role', 32)->nullable();
        });
        DB::table('forums')->insert([
            'name' => 'Staff',
            'min_read_role' => 'moderator',
            'min_write_role' => 'moderator',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $staff = DB::table('forums')->where('name', 'Staff')->value('id');
        if (DB::table('topics')->where('forum_id', $staff)->exists()
            || DB::table('forums')->where('name', '!=', 'Staff')
                ->where(static fn ($q) => $q->whereNotNull('min_read_role')->orWhereNotNull('min_write_role'))->exists()) {
            throw new RuntimeException(__('forum_access.unsafe_rollback'));
        }

        DB::table('forums')->where('name', 'Staff')->delete();
        Schema::table('forums', static function (Blueprint $table): void {
            $table->dropColumn(['min_read_role', 'min_write_role']);
        });
    }
};
