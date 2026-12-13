<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id
 * @property string $kind
 * @property string $name
 * @property string $description
 * @property string|null $category
 * @property string|null $source
 * @property int|null $workflow_id
 * @property array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}|null $graph
 * @property string $state
 * @property string|null $review_note
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $user
 */
class MarketplaceSubmission extends Model
{
    public const string IN_REVIEW = 'in_review';

    public const string PUBLISHED = 'published';

    public const string DECLINED = 'declined';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['graph' => 'array', 'published_at' => 'datetime'];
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
