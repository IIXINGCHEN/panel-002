<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Every query or call an app made of one kind in five minutes: how many, how
 * many failed, and how long they took (in the same steps as OtelRequest).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property string $service the app that made it
 * @property string $kind database, http, queue, rpc or other
 * @property string $target the kind of database, or the address called
 * @property string $name
 * @property string $hash
 * @property int $at unix time the five minutes start at
 * @property int $calls
 * @property int $errors
 * @property float $total_ms
 */
class OtelCall extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
