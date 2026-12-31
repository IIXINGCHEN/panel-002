<?php

namespace App\Console\Commands;

use App\Support\Explore\ChartAlerts;
use Illuminate\Console\Command;

class CheckChartAlerts extends Command
{
    protected $signature = 'charts:alerts';

    protected $description = 'Check the charts people set an alert on in Monitoring › Alerts';

    public function handle(ChartAlerts $alerts): int
    {
        $this->info('Checked '.$alerts->runDue().' alerts.');

        return self::SUCCESS;
    }
}
