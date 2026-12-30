<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            // When its schedule or destination last changed: a backup is late from then, not from before.
            $table->timestamp('backup_scheduled_at')->nullable()->after('backup_schedule');
            // When its people were asked to turn backups on, which happens once.
            $table->timestamp('backup_asked_at')->nullable()->after('backup_scheduled_at');
        });

        // Machines that already hold something ServerOS runs see it on Home and in the weekly
        // summary. Only machines that get their first app or database after this are emailed.
        $inventory = DB::getDriverName() === 'pgsql' ? 'inventory::text' : 'inventory';
        DB::table('machines')
            ->where(fn ($q) => $q->where('backup_schedule', '!=', 'off')->orWhereRaw("{$inventory} like ?", ['%"managed"%']))
            ->update(['backup_asked_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['backup_scheduled_at', 'backup_asked_at']);
        });
    }
};
