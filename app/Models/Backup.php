<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $machine_id
 * @property int|null $backup_destination_id
 * @property string|null $daemon_job_id
 * @property string|null $snapshot
 * @property string $service
 * @property string $service_name
 * @property string $trigger
 * @property int|null $keep how many the daemon was told to keep when it took this, or null when it wasn't told
 * @property string $state
 * @property bool $failed_after_snapshot a failed run that may have left a snapshot on the machine
 * @property int|null $bytes
 * @property string|null $location
 * @property CarbonImmutable|null $removed_from_destination_at when its copy at the destination was removed, to keep the number chosen
 * @property string|null $prune_error why older backups at the destination weren't all removed after this one
 * @property string|null $error
 * @property string|null $restore_job_id
 * @property string|null $restore_state
 * @property string|null $restore_error
 * @property CarbonImmutable|null $restored_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read BackupDestination|null $destination
 */
#[Fillable(['backup_destination_id', 'daemon_job_id', 'service', 'service_name', 'trigger', 'keep', 'state'])]
class Backup extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'removed_from_destination_at' => 'datetime', 'restored_at' => 'datetime', 'keep' => 'integer', 'failed_after_snapshot' => 'boolean'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<BackupDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toPageProps(): array
    {
        return [
            'id' => $this->id,
            'machine' => ['id' => $this->machine_id, 'name' => $this->machine->name],
            'destination' => $this->destination?->name,
            'service' => $this->service,
            'serviceName' => $this->service_name,
            'trigger' => $this->trigger,
            'state' => $this->state,
            'bytes' => $this->bytes,
            'location' => $this->location,
            'removedFromDestination' => $this->removed_from_destination_at !== null,
            'pruneError' => $this->prune_error,
            'error' => $this->error,
            'restore' => $this->restore_state === null ? null : [
                'state' => $this->restore_state,
                'error' => $this->restore_error,
                'at' => $this->restored_at?->toIso8601String(),
            ],
            'createdAt' => $this->created_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
        ];
    }
}
