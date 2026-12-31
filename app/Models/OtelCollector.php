<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * The OpenTelemetry collector ServerOS runs on a machine: apps send it their
 * traces, and it sends them on. The token is how it signs in to this panel.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property int|null $user_id
 * @property bool $tracer also trace apps that have no OpenTelemetry in them
 * @property string $token_hash
 * @property string $token
 * @property string|null $deployed_hash the settings it last went out with
 * @property string|null $job_id
 * @property string|null $error why it couldn't be sent to the machine
 * @property array<int|string, array{sent: int, failed: int, sentAt: string|null, failedAt: string|null}>|null $delivery by destination id
 * @property CarbonImmutable|null $seen_at
 * @property CarbonImmutable|null $trace_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine $machine
 * @property-read User|null $user
 * @property-read DaemonJob|null $job
 */
class OtelCollector extends Model
{
    protected $guarded = ['id', 'workspace_id', 'machine_id'];

    protected $hidden = ['token', 'token_hash'];

    protected $attributes = ['tracer' => false];

    protected function casts(): array
    {
        return [
            'tracer' => 'boolean',
            'token' => 'encrypted',
            'delivery' => 'array',
            'seen_at' => 'immutable_datetime',
            'trace_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (OtelCollector $collector): void {
            $collector->token = 'sotel_'.Str::random(48);
            $collector->token_hash = hash('sha256', $collector->token);
        });
    }

    public static function forToken(?string $token): ?self
    {
        return $token === null || ! str_starts_with($token, 'sotel_') ? null
            : self::query()->where('token_hash', hash('sha256', $token))->first();
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<DaemonJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(DaemonJob::class, 'job_id');
    }
}
