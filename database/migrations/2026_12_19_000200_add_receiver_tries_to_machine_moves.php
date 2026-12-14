<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            // Jobs sent to take the move's key off the destination's
            // receiver: each one that fails waits longer before the next.
            $table->unsignedSmallInteger('receiver_tries')->default(0)->after('receiver_job_id');
        });
    }

    public function down(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            $table->dropColumn('receiver_tries');
        });
    }
};
