<?php

namespace App\Console\Commands;

use App\Support\Edition;
use App\Support\Updates\DaemonNotes;
use App\Support\Updates\PanelUpdates;
use Illuminate\Console\Command;

class RefreshReleaseNotes extends Command
{
    protected $signature = 'releases:refresh-notes';

    protected $description = 'Read what each release changed from GitHub, for the update screens and What\'s new';

    public function handle(): int
    {
        // A self-hosted panel reads its own releases when it checks for updates.
        $panel = Edition::selfHosted() || PanelUpdates::check()['reached'];
        if (! DaemonNotes::refresh() || ! $panel) {
            $this->warn('Couldn’t reach GitHub for the release notes.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
