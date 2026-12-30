<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Moves everyone still on the original dashboard (from before ServerOS 4) to the new one. The
 * sidebar tells them, and they can go back in Settings › Appearance until 31 March 2027. Running
 * it again leaves alone whoever went back.
 */
class MoveToNewDashboard extends Command
{
    protected $signature = 'dashboard:move-to-new {--dry-run : Only count them}';

    protected $description = 'Move everyone still on the original dashboard to the new one';

    public function handle(): int
    {
        $left = User::query()->whereNull('dashboard_design')->whereNull('moved_to_new_dashboard_at');
        $count = $this->option('dry-run')
            ? $left->count()
            : $left->toBase()->update(['dashboard_design' => User::NEW_ACCOUNT_DASHBOARD, 'moved_to_new_dashboard_at' => now()]);

        $this->info($this->option('dry-run') ? "{$count} would move." : "Moved {$count}.");

        return self::SUCCESS;
    }
}
