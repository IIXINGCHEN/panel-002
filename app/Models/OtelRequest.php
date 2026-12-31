<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Every request an app answered on one route in five minutes: how many, how
 * many failed, and how long they took (b1 to b12 count them by time, in the
 * steps of LIMITS_MS; b12 is anything longer).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property string $service
 * @property string $route
 * @property int $status the HTTP status it was answered with, 0 when there isn't one
 * @property int $at unix time the five minutes start at
 * @property int $requests
 * @property int $errors
 * @property float $total_ms
 */
class OtelRequest extends Model
{
    public const int SECONDS = 300;

    /** @var list<int> */
    public const array LIMITS_MS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    public const int BUCKETS = 12;

    public $timestamps = false;

    protected $guarded = ['id'];
}
