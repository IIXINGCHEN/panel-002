<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An alert on a chart: a query checked every so often against a limit.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id who made it
 * @property string $name
 * @property array<string, mixed> $query App\Support\Explore\Query
 * @property string $looks_back how much time each check covers, like 15m
 * @property 'above'|'below' $limit_side which side of the limit is a problem
 * @property float $limit_value
 * @property int $every seconds between checks
 * @property bool $paused
 * @property 'new'|'ok'|'over' $state
 * @property int $misses checks in a row past the limit
 * @property float|null $value what the last check found
 * @property string|null $detail the group it found it in, when the query is split
 * @property string|null $error why the last check couldn't be made
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $next_at
 * @property CarbonImmutable|null $changed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 */
class ChartAlert extends Model
{
    /** @var list<int> */
    public const array EVERY = [60, 300, 900, 3600];

    /** One odd minute isn't an alert. */
    public const int CONFIRM_AFTER = 2;

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = ['paused' => false, 'state' => 'new', 'misses' => 0];

    protected function casts(): array
    {
        return ['query' => 'array', 'limit_value' => 'float', 'value' => 'float', 'paused' => 'boolean', 'checked_at' => 'datetime', 'next_at' => 'datetime', 'changed_at' => 'datetime'];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<ChartAlertEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ChartAlertEvent::class);
    }
}
