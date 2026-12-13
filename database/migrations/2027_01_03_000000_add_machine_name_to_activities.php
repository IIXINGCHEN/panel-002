<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each entry keeps the name of the machine it was about, so the record still reads "on web-1"
 * after web-1 is removed (machine_id goes null then). Old entries are filled from their machine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('machine_name', 120)->nullable()->after('machine_id');
        });

        DB::table('activities')->whereNotNull('machine_id')->update([
            'machine_name' => DB::table('machines')->select('name')->whereColumn('machines.id', 'activities.machine_id')->limit(1),
        ]);
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('machine_name');
        });
    }
};
