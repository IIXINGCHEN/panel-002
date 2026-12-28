<?php

namespace App\Jobs;

use App\Models\Project;
use App\Support\Projects\ProjectIcons;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FetchProjectIcon implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $projectId) {}

    public function handle(ProjectIcons $icons): void
    {
        $project = Project::query()->find($this->projectId);
        if ($project !== null) {
            $icons->refresh($project);
        }
    }
}
