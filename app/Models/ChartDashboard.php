<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Charts someone put on one page, in Monitoring › Dashboards.
 *
 * @phpstan-type Tile array{id: string, kind: 'chart'|'note', title: string, w: int, h: int, chart?: string, query?: array<string, mixed>, range?: string|null, about?: string, text?: string}
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id who made it
 * @property string $name
 * @property string|null $description
 * @property string $looks_back how far back every chart goes, like 24h
 * @property int $refresh seconds between reloads, 0 for never
 * @property list<array{field: string, op: string, value: mixed}>|null $filters set for every chart on it that has the field
 * @property list<Tile> $tiles in the order they're laid out
 * @property int $version goes up with each save, so two people don't write over each other
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $user
 */
class ChartDashboard extends Model
{
    protected $guarded = ['id', 'workspace_id'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'tiles' => 'array'];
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
}
