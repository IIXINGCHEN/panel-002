<?php

namespace App\Console\Commands;

use App\Support\Machines\QuietJobs;
use Illuminate\Console\Command;

class AskAboutQuietJobs extends Command
{
    protected $signature = 'jobs:ask';

    protected $description = 'Ask machines how the jobs they have gone quiet about went';

    public function handle(QuietJobs $jobs): int
    {
        $asked = $jobs->ask();
        $this->info("Asked about {$asked} ".($asked === 1 ? 'job' : 'jobs').'.');

        return self::SUCCESS;
    }
}
