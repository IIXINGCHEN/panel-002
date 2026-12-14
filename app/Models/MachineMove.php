<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * A move from one machine to another: of only its apps (mode apps, with
 * its apps and their copies), or of the whole machine (mode machine, with
 * its steps in `clone`: the step it's on and the job that step waits for,
 * what the destination's receiver and each copy said, every last copy and
 * every step putting it in place sent, the wait for the destination's
 * restart, whether the rows have swapped, and how a rollback or a cancel
 * clears up).
 *
 * @phpstan-type CloneStats array{bytes: int|null, files: int|null, seconds: int|null}
 * @phpstan-type CloneStart array{state: string, job: string|null, failed?: list<string>, error?: string|null}
 * @phpstan-type CloneDest array{state: string, jobs: list<string>, error?: string|null}
 * @phpstan-type Clone array{step: string, job: string|null, finals: list<string>, applies: list<string>, swapped: bool, receiver?: array{user: string, staging: string|null, free_bytes: int|null}, sent?: CloneStats, final?: CloneStats, boot_ts?: int|null, waiting_since?: string, wait_from?: string, rebooting?: bool, to_name?: string, domains?: array{tunnel: bool, cloudflare: list<string>, manual: list<string>}, back?: array{start: CloneStart|null, dest: CloneDest|null}, cleanup?: array{state: string, job: string|null, tries: int}}
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $from_machine_id
 * @property int $to_machine_id
 * @property int|null $user_id
 * @property string $state
 * @property string $mode apps (deploys the apps ServerOS deployed and copies their data) or machine (copies everything, then the rows swap their hardware)
 * @property Clone|null $clone a machine move's steps (MachineClones)
 * @property int|null $active_from
 * @property int $round
 * @property string|null $error
 * @property string|null $private_key
 * @property string|null $public_key
 * @property string|null $host_key
 * @property string|null $receiver_state
 * @property string|null $receiver_job_id
 * @property int $receiver_tries
 * @property list<array{key: string, job: string|null, start?: string|null, error?: string|null}>|null $stopped
 * @property list<array{key: string, job: string|null}>|null $destination_stopped
 * @property array{state: string, apps: array<string, bool>, hooks: list<int>, docker_hub: list<int>}|null $handover
 * @property list<array{rule: string, state: string, job: string|null, error: string|null, left?: bool}>|null $firewall
 * @property array{state: string, job: string|null, tries?: int, error?: string}|null $tunnel
 * @property string|null $tunnel_token
 * @property CarbonImmutable|null $switched_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine $from
 * @property-read Machine $to
 * @property-read User|null $user
 * @property-read Collection<int, MachineMoveApp> $apps
 * @property-read Collection<int, MachineMoveCopy> $copies
 */
#[Fillable(['workspace_id', 'from_machine_id', 'to_machine_id', 'user_id', 'state', 'mode'])]
#[Hidden(['private_key', 'tunnel_token'])]
class MachineMove extends Model
{
    /** States a machine can't start another move from, or be removed in. */
    public const array ACTIVE = ['copying', 'ready', 'switching', 'switched', 'rolling_back', 'failed'];

    /** @var array<string, mixed> */
    protected $attributes = ['mode' => 'apps'];

    protected static function booted(): void
    {
        // The unique active_from lets the database refuse a second move
        // from a machine, even when two starts race past every check.
        static::saving(function (MachineMove $move) {
            $move->active_from = $move->isActive() ? $move->from_machine_id : null;
            // The tunnel's token is kept only while the move may still need it.
            if (! $move->isActive()) {
                $move->tunnel_token = null;
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'private_key' => 'encrypted',
            'tunnel_token' => 'encrypted',
            'stopped' => 'array',
            'destination_stopped' => 'array',
            'handover' => 'array',
            'firewall' => 'array',
            'tunnel' => 'array',
            'clone' => 'array',
            'switched_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'from_machine_id');
    }

    /** @return BelongsTo<Machine, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'to_machine_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<MachineMoveApp, $this> */
    public function apps(): HasMany
    {
        return $this->hasMany(MachineMoveApp::class)->orderBy('name');
    }

    /** @return HasManyThrough<MachineMoveCopy, MachineMoveApp, $this> */
    public function copies(): HasManyThrough
    {
        return $this->hasManyThrough(MachineMoveCopy::class, MachineMoveApp::class);
    }

    /** Whether it copies the whole machine, rather than only its apps. */
    public function whole(): bool
    {
        return $this->mode === 'machine';
    }

    public function isActive(): bool
    {
        return in_array($this->state, self::ACTIVE, true);
    }
}
