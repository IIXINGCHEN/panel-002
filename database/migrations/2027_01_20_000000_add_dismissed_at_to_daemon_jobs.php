<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When someone marked a failed deploy as done, so it no longer counts as needing fixing. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daemon_jobs', fn (Blueprint $table) => $table->timestamp('dismissed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('daemon_jobs', fn (Blueprint $table) => $table->dropColumn('dismissed_at'));
    }
};
