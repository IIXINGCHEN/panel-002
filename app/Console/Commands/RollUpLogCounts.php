<?php

namespace App\Console\Commands;

use App\Support\Logs\LogCounts;
use Illuminate\Console\Command;

class RollUpLogCounts extends Command
{
    protected $signature = 'logs:roll-up-counts';

    protected $description = 'Sum each finished hour of log line counts, so the Logs chart over days reads hours instead of every minute';

    public function handle(): int
    {
        $hours = LogCounts::rollUpHours();
        $this->info($hours === 1 ? 'Summed 1 hour.' : "Summed {$hours} hours.");

        return self::SUCCESS;
    }
}
