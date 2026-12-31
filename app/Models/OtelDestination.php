<?php

namespace App\Models;

use App\Support\Machines\MachineMetadata;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An OpenTelemetry service of the workspace's own: its OTLP address, the
 * headers that sign in to it, what's sent there and for which machines.
 *
 * @phpstan-type SignalStatus array{at: string|null, count: int|null, error: string|null, refused: bool, tried: string|null}
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id
 * @property string $name
 * @property string $endpoint the OTLP base address, without /v1/traces
 * @property array<string, string>|null $headers never sent to the browser
 * @property bool $traces
 * @property bool $metrics
 * @property bool $logs
 * @property bool $panel a self-hosted panel's own traces and logs go here too
 * @property bool $paused
 * @property list<array{field: string, value: string}>|null $applies_to which machines: empty is all of them, else any rule that matches
 * @property array<string, SignalStatus>|null $status how each signal's last send went
 * @property array<string, mixed>|null $cursors how far logs and jobs have been sent
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $user
 */
class OtelDestination extends Model
{
    /** @var list<string> */
    public const array SIGNALS = ['traces', 'metrics', 'logs'];

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['headers', 'cursors'];

    protected $attributes = ['traces' => true, 'metrics' => true, 'logs' => false, 'panel' => false, 'paused' => false];

    protected function casts(): array
    {
        return [
            'headers' => 'encrypted:array',
            'traces' => 'boolean',
            'metrics' => 'boolean',
            'logs' => 'boolean',
            'panel' => 'boolean',
            'paused' => 'boolean',
            'applies_to' => 'array',
            'status' => 'array',
            'cursors' => 'array',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coversEverything(): bool
    {
        return ($this->applies_to ?? []) === [];
    }

    public function covers(Machine $machine): bool
    {
        if ($this->coversEverything()) {
            return true;
        }
        foreach ($this->applies_to ?? [] as $rule) {
            if ($rule['field'] === 'machine' ? (int) $rule['value'] === $machine->id : MachineMetadata::matches($machine, $rule['field'], $rule['value'])) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, Machine> the connected machines it covers */
    public function machines(): Collection
    {
        return $this->workspace->machines()->whereNotNull('uid')->with('tags')->orderBy('name')->get()
            ->filter(fn (Machine $machine) => $this->covers($machine))->values();
    }

    /** @return SignalStatus */
    public function signal(string $signal): array
    {
        $status = $this->status[$signal] ?? [];

        return [
            'at' => $status['at'] ?? null,
            'count' => $status['count'] ?? null,
            'error' => $status['error'] ?? null,
            'refused' => $status['refused'] ?? false,
            'tried' => $status['tried'] ?? null,
        ];
    }
}
