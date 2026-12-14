<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            // The destination's containers the move stopped: at the
            // switch-over, everything but the databases the final copy
            // restores into, so nothing holds them open: [{key, job}]
            $table->json('destination_stopped')->nullable()->after('stopped');
        });
    }

    public function down(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            $table->dropColumn('destination_stopped');
        });
    }
};
