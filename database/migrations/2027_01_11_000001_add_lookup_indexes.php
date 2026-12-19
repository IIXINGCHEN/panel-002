<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Postgres doesn't index a foreign key by itself (MySQL does), so these lookups
 * read the whole table every time. On prod that was ~1,100 scans a minute of the
 * machines table (32 MB each) to find one workspace's machines, and the hourly
 * service reading prune read the whole 800 MB service_samples table twice.
 *
 * An index is only added where no index on exactly that column exists yet, so on
 * MySQL, which already has one for each foreign key, nothing is doubled. On
 * Postgres they're built without locking the tables.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, list<string>> */
    private const INDEXES = [
        'machines' => ['workspace_id', 'machine_policy_id', 'backup_destination_id'],
        'user_workspace' => ['user_id'],
        'machine_vulnerabilities' => ['vulnerability_id'],
        'image_vulnerabilities' => ['vulnerability_id'],
        'daemon_jobs' => ['workflow_run_id', 'agent_fix_id'],
        'service_samples' => ['ts'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column) || Schema::hasIndex($table, [$column])) {
                    continue;
                }

                $name = "{$table}_{$column}_index";
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("create index concurrently if not exists {$name} on {$table} ({$column})");

                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($column, $name) {
                    $blueprint->index($column, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            foreach ($columns as $column) {
                $name = "{$table}_{$column}_index";
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($name) {
                        $blueprint->dropIndex($name);
                    });
                }
            }
        }
    }
};
