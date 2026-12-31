<?php

namespace App\Console\Commands;

use App\Jobs\SendTelemetry;
use App\Models\OtelCall;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\OtelRequest;
use App\Models\OtelTrace;
use App\Support\Otel\Collectors;
use App\Support\Otel\Metrics;
use App\Support\Otel\OldReadings;
use App\Support\Otel\PanelEvents;
use Illuminate\Console\Command;

class SendWorkspaceTelemetry extends Command
{
    protected $signature = 'telemetry:send {--collectors : bring the collectors on machines up to date} {--prune : delete traces, counts and metrics past their days, and join older ones into longer steps}';

    protected $description = 'Send metrics, logs and deploy traces to the OpenTelemetry services workspaces set up in Monitoring › Telemetry';

    public function handle(Collectors $collectors): int
    {
        if ($this->option('prune')) {
            $this->prune();

            return self::SUCCESS;
        }
        if ($this->option('collectors')) {
            $sent = 0;
            foreach (OtelCollector::query()->with(['machine.tags', 'workspace.owner', 'user', 'job'])->lazyById(100) as $collector) {
                $sent += rescue(fn () => $collectors->bringUpToDate($collector), false) ? 1 : 0;
            }
            $this->info("Sent out {$sent} collectors.");

            return self::SUCCESS;
        }

        $queued = 0;
        foreach (OtelDestination::query()->where('paused', false)->pluck('id') as $id) {
            SendTelemetry::dispatch((int) $id);
            $queued++;
        }
        $this->info("Queued {$queued} sends.");

        return self::SUCCESS;
    }

    private function prune(): void
    {
        $before = now()->subDays(max(1, (int) config('otel.keep_days')));
        // A batch at a time, so a busy table isn't held for long.
        do {
            $ids = OtelTrace::query()->where('started_at', '<', (int) $before->valueOf())->limit(2000)->pluck('id');
            OtelTrace::query()->whereKey($ids)->delete();
        } while ($ids->count() === 2000);
        $counted = now()->subDays(max(1, (int) config('otel.count_days')))->getTimestamp();
        foreach ([OtelRequest::class, OtelCall::class] as $model) {
            do {
                $ids = $model::query()->where('at', '<', $counted)->limit(5000)->pluck('id');
                $model::query()->whereKey($ids)->delete();
            } while ($ids->count() === 5000);
        }
        Metrics::prune();
        OldReadings::join();
        PanelEvents::prune();
    }
}
