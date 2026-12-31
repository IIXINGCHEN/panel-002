<?php

namespace App\Console\Commands;

use App\Support\Machines\AutoClean;
use Illuminate\Console\Command;

class CleanDueDisks extends Command
{
    protected $signature = 'disks:clean-due';

    protected $description = 'Free up space on machines that clear their disk by themselves';

    public function handle(AutoClean $clean): int
    {
        $started = $clean->run();
        if ($started > 0) {
            $this->info("Scanning {$started} machine(s) to clear.");
        }

        return self::SUCCESS;
    }
}
