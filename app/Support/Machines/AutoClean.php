<?php

namespace App\Support\Machines;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Health\WorkspaceHealth;
use RuntimeException;

/**
 * Clearing a machine's disk without anybody pressing the button, once
 * somebody turned it on: a scan, then only what the Storage tab ticks for
 * them. It never touches crash dumps or a running container's log.
 */
final class AutoClean
{
    public const string TRIGGER = 'auto-clean';

    public const array SCHEDULES = ['off', 'weekly', 'full'];

    /** From here a disk counts as nearly full, as it does on Home. */
    public const int FULL = WorkspaceHealth::DISK_WARN;

    /** How long after the last one the next is due. */
    private const array HOURS = ['weekly' => 6 * 24 + 23, 'full' => 23];

    /** After one that didn't finish. */
    private const int RETRY_HOURS = 6;

    /** Less than this isn't worth the next build starting without its cache. */
    private const int AT_LEAST = 100 * 1024 * 1024;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /** Scans the machines whose clean-up is due. What each scan finds is cleared once it's in. */
    public function run(): int
    {
        $due = Machine::query()
            ->whereIn('disk_clean_schedule', array_keys(self::HOURS))
            ->whereNotNull('uid')
            ->whereNull('disconnected_at')
            ->where('last_seen_at', '>=', now()->subSeconds(60))
            ->with('workspace.owner')
            ->orderBy('id')
            ->get()
            ->filter(self::due(...));
        $tried = DaemonJob::query()->whereIn('machine_id', $due->pluck('id'))->where('trigger', self::TRIGGER)
            ->where('created_at', '>=', now()->subHours(self::RETRY_HOURS))->pluck('machine_id')->flip();

        $started = 0;
        foreach ($due as $machine) {
            if (! $tried->has($machine->id) && ! self::busy($machine) && $this->send($machine, 'disk_usage', ['type' => 'disk_usage'], DiskUsage::TIMEOUT)) {
                $started++;
            }
        }

        return $started;
    }

    public function jobFinished(DaemonJob $job): void
    {
        $machine = $job->machine->refresh();
        // Turned off while it was scanning: nothing is cleared.
        if ($job->trigger !== self::TRIGGER || $job->state !== 'succeeded' || $machine->disk_clean_schedule === 'off') {
            return;
        }
        $result = is_array($job->result) ? $job->result : [];

        match ($job->kind) {
            'disk_usage' => $this->scanned($machine, $result),
            'disk_clean' => $this->cleared($machine, $result),
            default => null,
        };
    }

    /** @return array{when: string, ranAt: string|null, freed: int|null} */
    public static function present(Machine $machine): array
    {
        return [
            'when' => $machine->disk_clean_schedule ?? 'off',
            'ranAt' => $machine->disk_clean_ran_at?->toIso8601String(),
            'freed' => $machine->disk_clean_freed,
        ];
    }

    private static function due(Machine $machine): bool
    {
        $last = $machine->disk_clean_ran_at;

        return DaemonJobQueue::canCleanDisk($machine)
            && ($last === null || $last->lt(now()->subHours(self::HOURS[$machine->disk_clean_schedule])))
            && ($machine->disk_clean_schedule !== 'full' || $machine->fullestDisk() >= self::FULL);
    }

    /** @param  array<string, mixed>  $result */
    private function scanned(Machine $machine, array $result): void
    {
        $safe = DiskReport::safe($machine, $result);
        if ($safe === null) {
            return;
        }
        if ($safe['bytes'] < self::AT_LEAST || ($machine->disk_clean_schedule === 'full' && ! self::nearlyFull($machine, $result))) {
            self::ran($machine, 0);

            return;
        }
        // A deploy that started meanwhile may have built an image it hasn't
        // run yet. It's tried again later.
        if (! self::busy($machine)) {
            $this->send($machine, 'disk_clean', ['type' => 'disk_clean', 'what' => $safe['what'], 'images' => $safe['images'], 'build_cache' => $safe['build_cache']], DiskUsage::CLEAN_TIMEOUT);
        }
    }

    /** @param  array<string, mixed>  $result */
    private function cleared(Machine $machine, array $result): void
    {
        $freed = is_int($result['freed'] ?? null) ? max(0, $result['freed']) : 0;
        self::ran($machine, $freed);
        if ($freed > 0) {
            $done = array_filter(is_array($result['done'] ?? null) ? $result['done'] : [], fn ($row) => is_array($row) && ($row['bytes'] ?? 0) > 0);
            Activity::system($machine->workspace_id, 'machine.disk_clean', $machine->name, $machine, [
                'what' => array_column($done, 'what'), 'freed' => $freed, 'automatic' => true,
            ]);
        }
    }

    /**
     * Whether a disk this can clear anything on is nearly full: the main
     * one, or the one Docker keeps its images on.
     *
     * @param  array<string, mixed>  $result
     */
    private static function nearlyFull(Machine $machine, array $result): bool
    {
        $percent = fn (mixed $used, mixed $total): int => is_int($used) && is_int($total) && $total > 0 ? (int) floor($used / $total * 100) : 0;
        if ($percent($result['used'] ?? null, $result['total'] ?? null) >= self::FULL) {
            return true;
        }
        $store = is_array($result['store'] ?? null) ? $result['store'] : [];
        if (($store['here'] ?? true) !== false || ! is_string($store['root'] ?? null)) {
            return false;
        }
        $disk = collect($machine->volumes())
            ->filter(fn (array $disk) => str_starts_with($store['root'].'/', rtrim($disk['mount'], '/').'/'))
            ->sortByDesc(fn (array $disk) => strlen($disk['mount']))
            ->first();

        return $disk !== null && $percent($disk['used'], $disk['total']) >= self::FULL;
    }

    /** Whether the machine has work under way, besides reading something for a page. */
    private static function busy(Machine $machine): bool
    {
        return DaemonJob::query()->where('machine_id', $machine->id)
            ->whereIn('state', ['queued', 'accepted', 'running'])
            ->get()
            // A check for updates can install them too.
            ->contains(fn (DaemonJob $job) => ! $job->isStale() && (! in_array($job->kind, DaemonJobQueue::READS, true) || ($job->command['job']['apply'] ?? false)));
    }

    /** @param  array<string, mixed>  $job */
    private function send(Machine $machine, string $kind, array $job, int $timeout): bool
    {
        $owner = $machine->workspace->owner;
        if ($owner === null || $this->queue->unavailable($machine) !== null) {
            return false;
        }

        try {
            $this->queue->queue($machine, $owner, $kind, $job, null, $timeout, trigger: self::TRIGGER, audit: false);
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    private static function ran(Machine $machine, int $freed): void
    {
        $machine->forceFill(['disk_clean_ran_at' => now(), 'disk_clean_freed' => $freed])->save();
    }
}
