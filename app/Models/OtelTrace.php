<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One machine's part of a trace. A request that crosses machines has a row
 * for each, joined again by trace_id when it's shown.
 *
 * @phpstan-type Span array{id: string, parent: string|null, service: string, name: string, kind: string, at: int, us: int, error: bool, message?: string, attributes?: array<string, string>, exceptions?: list<array{type: string, message: string, stack: string}>}
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property string $trace_id
 * @property string $service
 * @property string $name
 * @property int $started_at unix time in ms
 * @property int $duration_us
 * @property bool $error
 * @property string|null $failure what it failed with, in a line
 * @property bool $entry whether the trace started on this machine, so lists show it once
 * @property int $span_count
 * @property list<Span> $spans
 * @property-read Machine $machine
 */
class OtelTrace extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['error' => 'boolean', 'entry' => 'boolean', 'started_at' => 'integer', 'duration_us' => 'integer', 'spans' => 'array'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
