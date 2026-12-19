<?php

namespace App\Support\Logs;

use App\Models\Workspace;
use App\Models\WorkspaceLogStore;
use Illuminate\Support\Facades\DB;

final class LogVolume
{
    /**
     * @return array{bytes: int|null, ownStorage: int, rows: list<array{id: int, name: string, plan: string|null, lines: int, top: string|null, topLines: int, limit: int, kept: int, dropped: int}>}
     */
    public static function summary(int $limit = 15): array
    {
        $since = (int) (now()->subDay()->getTimestamp() * 1000);
        $own = WorkspaceLogStore::query()->with('workspace')->where('enabled', true)->get()
            ->filter(fn (WorkspaceLogStore $store) => $store->workspace->hasOwnLogStorage())
            ->pluck('workspace_id')->values()->all();
        $sum = fn (string $table, string $column, int $from, ?int $until) => DB::connection(LogStore::ours())->table($table)
            ->join('machines', 'machines.id', '=', "{$table}.machine_id")
            ->where("{$table}.{$column}", '>=', $from)
            ->when($until !== null, fn ($q) => $q->where("{$table}.{$column}", '<', $until))
            ->whereNotIn('machines.workspace_id', $own)
            ->groupBy('machines.workspace_id', "{$table}.service")
            ->select('machines.workspace_id', "{$table}.service", DB::raw('sum(n) as line_count'))
            ->get();

        // Whole hours from their sums, and the minutes either side of them.
        $firstHour = $since + (LogCounts::HOUR - $since % LogCounts::HOUR) % LogCounts::HOUR;
        $hoursUntil = LogCounts::keepsHours() ? LogCounts::hoursUntil() : null;
        $parts = $hoursUntil !== null && $hoursUntil > $firstHour
            ? [$sum('log_counts', 'minute', $since, $firstHour), $sum('log_count_hours', 'hour', $firstHour, $hoursUntil), $sum('log_counts', 'minute', $hoursUntil, null)]
            : [$sum('log_counts', 'minute', $since, null)];

        $byService = collect($parts)->flatten(1)
            ->groupBy(fn ($row) => $row->workspace_id.'|'.$row->service)
            ->map(fn ($rows) => (object) ['workspace_id' => $rows->first()->workspace_id, 'service' => $rows->first()->service, 'line_count' => $rows->sum('line_count')])
            ->values()
            ->groupBy('workspace_id');

        $totals = $byService->map(fn ($services) => (int) $services->sum('line_count'))->sortDesc()->take($limit);
        $workspaces = Workspace::query()->whereIn('id', $totals->keys())->get()->keyBy('id');

        $rows = [];
        foreach ($totals as $id => $lines) {
            $workspace = $workspaces->get($id);
            if ($workspace === null) {
                continue;
            }
            $top = $byService->get($id)->sortByDesc(fn ($service) => (int) $service->line_count)->first();
            $today = LogQuota::today($workspace);
            $rows[] = [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'plan' => $workspace->effectivePlan()?->value,
                'lines' => $lines,
                'top' => $top?->service,
                'topLines' => (int) ($top->line_count ?? 0),
                'limit' => $today['limit'],
                'kept' => $today['kept'],
                'dropped' => $today['dropped'],
            ];
        }

        return ['bytes' => self::bytes(), 'ownStorage' => count($own), 'rows' => $rows];
    }

    private static function bytes(): ?int
    {
        if (DB::getDriverName() !== 'pgsql') {
            return null;
        }

        return (int) DB::scalar("select pg_total_relation_size('log_entries')");
    }
}
