<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the workspace's own metrics with one set of labels. Its readings
 * are in otel_points, by the minute.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $machine_id null when it came in over the API
 * @property string $service the app it's from
 * @property string $name
 * @property string $kind counter, gauge or histogram
 * @property string $unit as the app gave it, like ms or By
 * @property string|null $description
 * @property array<string, string>|null $labels
 * @property string $hash
 * @property CarbonImmutable|null $seen_at
 */
class OtelSeries extends Model
{
    protected $table = 'otel_series';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['labels' => 'array', 'seen_at' => 'datetime'];
    }
}
