<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A backup of a machine that has since left the workspace. The backups table goes with the machine;
 * this keeps what an evidence pack says about each one, for as long as the activity record is kept.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property string $machine_name
 * @property string $service_name
 * @property string $trigger
 * @property string $state
 * @property int|null $bytes
 * @property string|null $error
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
class PastBackup extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'finished_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** Keeps the last year of a machine's backups for the workspace it's about to leave. */
    public static function keep(Machine $machine): void
    {
        DB::transaction(function () use ($machine) {
            self::query()->where('workspace_id', $machine->workspace_id)->where('machine_id', $machine->id)->delete();
            self::query()->insertUsing(
                ['workspace_id', 'machine_id', 'machine_name', 'service_name', 'trigger', 'state', 'bytes', 'error', 'finished_at', 'created_at'],
                DB::table('backups')->join('machines', 'machines.id', '=', 'backups.machine_id')
                    ->where('backups.machine_id', $machine->id)
                    ->where('backups.created_at', '>=', now()->subDays(Activity::KEEP_DAYS)->startOfDay())
                    ->orderBy('backups.id')
                    ->select(['machines.workspace_id', 'machines.id', 'machines.name', 'backups.service_name', 'backups.trigger', 'backups.state', 'backups.bytes', 'backups.error', 'backups.finished_at', 'backups.created_at']),
            );
        });
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subDays(Activity::KEEP_DAYS)->startOfDay());
    }
}
