<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The Logs chart over a week or a month summed every minute of every service
 * in the window: ~26,000 scattered table pages for two machines, up to 30 s
 * when they weren't cached. log_count_hours keeps each finished hour's sum,
 * filled from log_counts by logs:roll-up-counts. On Postgres its unique index
 * carries n too, so the chart reads only the index.
 *
 * log_counts gets an index on minute: the roll-up and the admin's last-day
 * log volume read one window across every machine, which was a full scan.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $postgres = DB::getDriverName() === 'pgsql';

        if (! Schema::hasIndex('log_counts', ['minute'])) {
            if ($postgres) {
                DB::statement('create index concurrently if not exists log_counts_minute_index on log_counts (minute)');
            } else {
                Schema::table('log_counts', function (Blueprint $table) {
                    $table->index('minute');
                });
            }
        }

        if (! Schema::hasTable('log_count_hours')) {
            Schema::create('log_count_hours', function (Blueprint $table) use ($postgres) {
                $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
                $table->bigInteger('hour');
                $table->string('service', 200);
                $table->string('level', 10);
                $table->unsignedBigInteger('n');

                if (! $postgres) {
                    $table->unique(['machine_id', 'hour', 'service', 'level']);
                }
                $table->index('hour');
            });

            if ($postgres) {
                DB::statement('create unique index log_count_hours_machine_id_hour_service_level_unique on log_count_hours (machine_id, hour, service, level) include (n)');
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_count_hours');

        if (Schema::hasIndex('log_counts', 'log_counts_minute_index')) {
            Schema::table('log_counts', function (Blueprint $table) {
                $table->dropIndex('log_counts_minute_index');
            });
        }
    }
};
