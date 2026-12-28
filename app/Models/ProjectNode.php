<?php

namespace App\Models;

use App\Support\Projects\ProjectIcons;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $project_id
 * @property int $machine_id
 * @property string $name
 * @property string $kind
 * @property string|null $template
 * @property int|null $environment_id
 * @property int|null $origin_id
 * @property string|null $data_state
 * @property string|null $data_error
 * @property string|null $data_job_id
 * @property CarbonImmutable|null $data_at
 * @property CarbonImmutable|null $removing_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Project $project
 * @property-read Machine $machine
 * @property-read ProjectEnvironment|null $environment
 * @property-read ProjectNode|null $origin
 */
#[Fillable(['machine_id', 'environment_id', 'name', 'kind', 'template', 'origin_id'])]
class ProjectNode extends Model
{
    public const array KINDS = ['app', 'database', 'cache', 'storage', 'websockets'];

    protected static function booted(): void
    {
        static::created(fn (ProjectNode $node) => ProjectIcons::due($node->project_id));
        static::deleted(fn (ProjectNode $node) => ProjectIcons::due($node->project_id));
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    protected function casts(): array
    {
        return ['data_at' => 'immutable_datetime', 'removing_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<ProjectEnvironment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(ProjectEnvironment::class, 'environment_id');
    }

    /** @return BelongsTo<ProjectNode, $this> */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(self::class, 'origin_id');
    }

    public function isApp(): bool
    {
        return $this->kind === 'app';
    }

    public function machineMoved(): bool
    {
        return $this->machine->workspace_id !== $this->project->workspace_id;
    }
}
