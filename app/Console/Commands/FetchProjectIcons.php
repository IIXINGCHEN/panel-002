<?php

namespace App\Console\Commands;

use App\Jobs\FetchProjectIcon;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('projects:icons')]
#[Description('Look up the favicon of projects that are due')]
class FetchProjectIcons extends Command
{
    private const int BATCH = 20;

    public function handle(): int
    {
        $due = Project::query()->where('icon_due_at', '<=', now())->orderBy('icon_due_at')->limit(self::BATCH)->pluck('id');
        foreach ($due as $id) {
            // Taken for a while, so it isn't queued twice, and comes back if the job is lost.
            Project::query()->whereKey($id)->toBase()->update(['icon_due_at' => now()->addMinutes(30)]);
            FetchProjectIcon::dispatch($id);
        }

        return self::SUCCESS;
    }
}
