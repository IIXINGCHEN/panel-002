<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            // Off until somebody turns it on: weekly, or only while a disk is nearly full.
            $table->string('disk_clean_schedule', 10)->default('off')->after('disk_percent');
            // When it last ran by itself, and what that freed (0: nothing worth clearing).
            $table->timestamp('disk_clean_ran_at')->nullable()->after('disk_clean_schedule');
            $table->unsignedBigInteger('disk_clean_freed')->nullable()->after('disk_clean_ran_at');
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['disk_clean_schedule', 'disk_clean_ran_at', 'disk_clean_freed']);
        });
    }
};
