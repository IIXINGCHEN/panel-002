<?php

namespace App\Console\Commands;

use App\Support\Updates\PanelPorts;
use App\Support\Updates\PanelUpdates;
use Illuminate\Console\Command;

class ClaimPanelUpdate extends Command
{
    protected $signature = 'panel:update-claim
        {--machine= : Which of the panel’s machines this server is}
        {--share= : Whether ports 80 and 443 can be shared here: ok, shared, or why not}';

    protected $description = 'Hand the server what someone asked for in the panel: an update, or sharing ports 80 and 443 with its apps';

    public function handle(): int
    {
        [$machine, $state] = [$this->option('machine'), $this->option('share')];
        // An older script doesn't say, and can't share them.
        $shares = is_string($state) && $state !== '';
        if ($shares) {
            PanelPorts::report(is_string($machine) ? $machine : '', $state);
        }

        $update = PanelUpdates::claim();
        if ($update !== null) {
            $this->line("{$update->id} {$update->version}");
        } elseif ($shares && PanelPorts::claim()) {
            $this->line('share');
        }

        return self::SUCCESS;
    }
}
