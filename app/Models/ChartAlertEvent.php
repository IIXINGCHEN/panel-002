<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A time a chart was past its limit.
 *
 * @property int $id
 * @property int $chart_alert_id
 * @property float|null $value the furthest past it went
 * @property string|null $detail
 * @property string|null $why what stood out when it went past
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 */
class ChartAlertEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'float', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
