<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('panel_updates', function (Blueprint $table) {
            $table->timestamp('run_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('panel_updates', function (Blueprint $table) {
            $table->dropColumn('run_at');
        });
    }
};
