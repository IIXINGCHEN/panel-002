<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The machine page sums a month of a machine's samples (its traffic) and charts
 * its last day. Samples from every machine are written side by side, so one
 * machine's month is one row on each of ~20,000 table pages: a cold read took
 * 7-30 s on prod. This index carries the readings next to (machine_id, ts), so
 * those reads come from a few hundred index pages instead.
 *
 * Postgres only skips the table for pages it knows are all-visible, which
 * vacuum records. Samples are only ever added and pruned, and by default
 * autovacuum waited for ~20% of the table in new rows (days), so it vacuums
 * after every 20,000 new samples instead.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'machine_samples_machine_id_ts_readings_index';

    private const READINGS = ['cpu', 'cpu_max', 'mem_used', 'mem_max', 'disk_percent', 'net_rx', 'net_tx'];

    public function up(): void
    {
        $postgres = DB::getDriverName() === 'pgsql';

        if (! Schema::hasIndex('machine_samples', self::INDEX)) {
            if ($postgres) {
                DB::statement('create index concurrently if not exists '.self::INDEX.' on machine_samples (machine_id, ts) include ('.implode(', ', self::READINGS).')');
            } else {
                Schema::table('machine_samples', function (Blueprint $table) {
                    $table->index(['machine_id', 'ts', ...self::READINGS], self::INDEX);
                });
            }
        }

        if ($postgres && $this->vacuumsOnInserts()) {
            DB::statement('alter table machine_samples set (autovacuum_vacuum_insert_threshold = 20000, autovacuum_vacuum_insert_scale_factor = 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql' && $this->vacuumsOnInserts()) {
            DB::statement('alter table machine_samples reset (autovacuum_vacuum_insert_threshold, autovacuum_vacuum_insert_scale_factor)');
        }

        Schema::table('machine_samples', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }

    /** Postgres 13 added vacuuming on inserts; older servers don't know the setting. */
    private function vacuumsOnInserts(): bool
    {
        return (int) DB::selectOne('show server_version_num')->server_version_num >= 130000;
    }
};
