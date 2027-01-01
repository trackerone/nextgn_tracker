<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // NULL on ordinary accounts. The unique slot serializes concurrent installs.
            $table->boolean('installation_sysop')->nullable()->unique();
        });
        Schema::table('user_permission_overrides', function (Blueprint $table): void {
            $table->unsignedBigInteger('set_by_user_id')->nullable();
            $table->boolean('sysop_protected')->default(true);
        });
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('staff_contact_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('staff_contact_id');
        });
        Schema::table('user_permission_overrides', function (Blueprint $table): void {
            $table->dropColumn(['set_by_user_id', 'sysop_protected']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['installation_sysop']);
            $table->dropColumn('installation_sysop');
        });
    }
};
