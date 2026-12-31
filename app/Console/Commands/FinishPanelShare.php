<?php

namespace App\Console\Commands;

use App\Models\PanelPortShare;
use App\Support\Updates\PanelPorts;
use Illuminate\Console\Command;

class FinishPanelShare extends Command
{
    protected $signature = 'panel:share-finished {--failed= : Why the ports couldn’t be shared}';

    protected $description = 'Record how sharing ports 80 and 443 with this server’s apps went, then send the deploys that waited for it';

    public function handle(): int
    {
        $share = PanelPortShare::query()->where('status', PanelPortShare::RUNNING)->first();
        if ($share === null) {
            $this->error('Nobody asked for the ports to be shared.');

            return self::FAILURE;
        }

        $failed = $this->option('failed');
        if (is_string($failed) && $failed !== '') {
            PanelPorts::fail($share, $failed);
        } else {
            PanelPorts::finish($share);
        }
        $this->line($share->status);

        return self::SUCCESS;
    }
}
