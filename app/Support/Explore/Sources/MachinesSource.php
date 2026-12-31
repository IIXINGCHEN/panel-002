<?php

namespace App\Support\Explore\Sources;

use App\Models\MachineSample;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What each machine is using, minute by minute. */
final class MachinesSource extends Source
{
    public const string KEY = 'machines';

    public static function label(): string
    {
        return 'Machines';
    }

    public static function about(): string
    {
        return 'CPU, memory, disk, load and network on every machine, minute by minute.';
    }

    public function days(): int
    {
        return MachineSample::KEEP_DAYS;
    }

    protected function list(): array
    {
        return $this->machineFields();
    }

    protected function figures(): array
    {
        $has = fn (string $column) => "case when {$column} is null then 0 else 1 end";

        return [
            Measure::average('avg(cpu)', 'average', 'cpu', $has('cpu'), 'percent', 'CPU'),
            Measure::highest('max(cpu)', 'highest', 'cpu_max', 'percent', 'CPU'),
            ...$this->memory(),
            Measure::average('avg(memory_bytes)', 'average', 'mem_used', $has('mem_used'), 'bytes', 'Memory in use'),
            Measure::together('all(memory_bytes)', 'all machines together', 'mem_used', 'ts', 'bytes', 'Memory in use'),
            Measure::average('avg(disk)', 'average', 'disk_percent', $has('disk_percent'), 'percent', 'Disk'),
            Measure::highest('max(disk)', 'fullest', 'disk_percent', 'percent', 'Disk'),
            Measure::average('avg(load)', 'average', 'load_1', $has('load_1'), 'number', 'System load'),
            Measure::highest('max(load)', 'highest', 'load_1', 'number', 'System load'),
            Measure::average('avg(processes)', 'average', 'processes', $has('processes'), 'number', 'Processes'),
            Measure::perSecond('rate(received)', 'received', 'net_rx', 'bytes_per_second', 'Network'),
            Measure::perSecond('rate(sent)', 'sent', 'net_tx', 'bytes_per_second', 'Network'),
            Measure::sum('sum(received)', 'received in all', 'net_rx', 'bytes', 'Network'),
            Measure::sum('sum(sent)', 'sent in all', 'net_tx', 'bytes', 'Network'),
        ];
    }

    /** @return list<Measure> memory as a share of what each machine has, which only the panel knows */
    private function memory(): array
    {
        $sizes = [];
        foreach ($this->scope->machineIds() as $id) {
            $size = $this->scope->machine($id)['memory'] ?? null;
            if ($size !== null && $size > 0) {
                $sizes[] = "when {$id} then {$size}";
            }
        }
        $share = fn (string $column) => $sizes === [] ? 'cast(null as decimal)' : "{$column} * 100.0 / (case machine_id ".implode(' ', $sizes).' end)';
        $counts = $sizes === [] ? '0' : 'case when ('.$share('mem_used').') is null then 0 else 1 end';

        return [
            Measure::average('avg(memory)', 'average', $share('mem_used'), $counts, 'percent', 'Memory'),
            Measure::highest('max(memory)', 'highest', $share('mem_max'), 'percent', 'Memory'),
        ];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('machine_samples')->whereIntegerInRaw('machine_id', $this->scope->machineIds())->where('ts', '>=', $window->from)->where('ts', '<', $window->to);
    }

    protected function at(): string
    {
        return 'ts';
    }
}
