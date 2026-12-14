<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            // apps: the apps ServerOS deployed are deployed again on the
            // destination and their data copied. machine: everything on the
            // source is copied to a fresh destination as it is, then the two
            // machines' rows swap their hardware.
            $table->string('mode', 10)->default('apps')->after('state');
            // A machine move's steps, the jobs it sent, what they copied and
            // stopped, the wait for the destination's restart and whether the
            // rows have swapped: {step, job, receiver, sent, final, finals,
            // applies, boot_ts, waiting_since, wait_from, swapped, to_name, back,
            // cleanup}
            $table->json('clone')->nullable()->after('mode');
        });
    }

    public function down(): void
    {
        Schema::table('machine_moves', function (Blueprint $table) {
            $table->dropColumn(['mode', 'clone']);
        });
    }
};
