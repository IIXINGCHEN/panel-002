<?php

namespace App\Support\Health;

use App\Enums\MachineEnvironment;
use App\Models\Backup;
use App\Models\Machine;
use App\Support\Backups\BackupRunner;
use App\Support\Deploys\ServiceLabels;
use App\Support\Monitors\MonitorAlerts;
use Carbon\CarbonInterface;

/**
 * Says when a machine's scheduled backup is late, once until it's backed up
 * again, and asks once for backups on a machine that holds data and has none.
 */
class BackupWatcher
{
    /** How many hours after the last backup the next one is late: half a day, or a day, past when it was due. */
    private const array LATE_AFTER_HOURS = ['daily' => 36, 'weekly' => 8 * 24];

    /** A machine quiet for longer than this has been left behind; its people already know it's gone. */
    public const int GONE_AFTER_DAYS = 7;

    /** Time to set backups up unasked, after the first app or database that needs them. */
    public const int ASK_AFTER_HOURS = 24;

    /** What this keeps in a machine's alert_state. It's about the machine's role, not its hardware. */
    public const array STATE = ['backup_late', 'backup_off'];

    public function __construct(
        private readonly MonitorAlerts $alerts,
        private readonly BackupRunner $runner,
    ) {}

    /**
     * @param  array<string, mixed>  $state
     */
    public function check(Machine $machine, array &$state, bool $maintenance): int
    {
        return $this->late($machine, $state, $maintenance) + $this->off($machine, $state, $maintenance);
    }

    public static function isLate(Machine $machine): bool
    {
        $hours = self::LATE_AFTER_HOURS[$machine->backup_schedule] ?? null;
        // Everything it backed up was removed since: there's nothing left to be late with.
        if ($hours === null || ($machine->last_backup_at !== null && $machine->inventory !== null && $machine->backupableServices() === [])) {
            return false;
        }
        $from = collect([$machine->last_backup_at, $machine->backup_scheduled_at])->filter()->max() ?? $machine->created_at;

        return $from instanceof CarbonInterface && $from->lt(now()->subHours($hours));
    }

    public static function lateTitle(Machine $machine): string
    {
        return $machine->last_backup_at === null
            ? "{$machine->name} hasn’t been backed up yet"
            : "{$machine->name} hasn’t been backed up for ".$machine->last_backup_at->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE);
    }

    /** Whether it holds data that no schedule copies anywhere. */
    public static function isOff(Machine $machine): bool
    {
        return $machine->backup_schedule === 'off'
            && $machine->environment === MachineEnvironment::Production
            && $machine->backupableServices() !== [];
    }

    /** What would be lost with the machine: “shop-db”, “shop-db and ghost”, or “shop-db, ghost and 3 more”. */
    public static function holds(Machine $machine): string
    {
        $names = collect($machine->backupableServices())
            ->sortBy(fn (array $service) => ($service['kind'] ?? null) === 'database' ? 0 : 1)
            ->map(fn (array $service) => ServiceLabels::display($machine, $service))
            ->unique()->values();

        return $names->count() > 2
            ? "{$names[0]}, {$names[1]} and ".($names->count() - 2).' more'
            : $names->implode(' and ');
    }

    public static function holdsDatabase(Machine $machine): bool
    {
        return collect($machine->backupableServices())->contains(fn (array $service) => ($service['kind'] ?? null) === 'database');
    }

    /**
     * A database backups leave out because nobody has adopted it: the first
     * one the daemon could copy.
     *
     * @return array{key: string, name: string}|null
     */
    public static function unmanagedDatabase(Machine $machine): ?array
    {
        if ($machine->environment !== MachineEnvironment::Production) {
            return null;
        }
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (! is_array($service) || ! is_string($service['key'] ?? null) || ($service['kind'] ?? null) !== 'database'
                || ($service['details']['managed'] ?? null) === 'true' || ServiceLabels::isHidden($machine, $service)) {
                continue;
            }
            $image = $service['details']['image'] ?? null;
            $what = is_string($image) ? basename((string) preg_replace('/[:@].*$/', '', $image)) : (string) ($service['name'] ?? '');
            if (preg_match('/^(postgres|postgis|pgvector|timescaledb|mysql|mariadb|percona)/i', $what) === 1) {
                return ['key' => $service['key'], 'name' => ServiceLabels::display($machine, $service)];
            }
        }

        return null;
    }

    /** Why no backup has finished, as far as the panel can tell. */
    public function why(Machine $machine): string
    {
        if ($machine->backup_destination_id === null) {
            return 'It has nowhere to send them: its destination was removed or moved. Choose another one.';
        }
        if (($reason = $this->runner->unavailable($machine)) !== null) {
            return rtrim($reason, '.').'.';
        }
        $last = Backup::query()->where('machine_id', $machine->id)->whereIn('state', ['succeeded', 'failed'])->latest('id')->first(['id', 'state', 'error']);

        return $last?->state === 'failed'
            ? 'The last try failed'.($last->error ? ': '.rtrim($last->error, '.').'.' : '.')
            : 'Press Back up now to see where it stops.';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function late(Machine $machine, array &$state, bool $maintenance): int
    {
        $told = $state['backup_late'] ?? null;

        if (! self::isLate($machine)) {
            unset($state['backup_late']);

            // Turned off, or nothing left to back up: no longer late, but not backed up either.
            return is_int($told) && $machine->last_backup_at !== null && $machine->last_backup_at->getTimestamp() >= $told
                ? $this->backedUpAgain($machine, $told, $maintenance)
                : 0;
        }
        if ($told !== null || $maintenance) {
            return 0;
        }
        if ($machine->last_seen_at === null || $machine->last_seen_at->lt(now()->subDays(self::GONE_AFTER_DAYS))) {
            // Kept, so a machine that comes back gets its next backup before anyone hears it's late.
            $state['backup_late'] = false;

            return 0;
        }

        $state['backup_late'] = now()->getTimestamp();
        $this->alerts->notify($machine->workspace, 'backup.late', self::lateTitle($machine), [
            'It’s set to back up '.($machine->backup_schedule === 'weekly' ? 'every week' : 'every day').', and '
                .($machine->last_backup_at === null ? 'no backup has finished yet.' : 'the next backup is overdue.'),
            $this->why($machine),
        ], $machine->workspace->url('/backups'), true, 'Open backups', self::about($machine));

        return 1;
    }

    private function backedUpAgain(Machine $machine, int $told, bool $maintenance): int
    {
        $subject = "{$machine->name} is backed up again";
        $lines = ['The latest backup worked.'];
        $url = $machine->workspace->url('/backups');

        // A backup that failed on the way already sent its own “backing up again” (JobAlerts).
        $said = Backup::query()->where('machine_id', $machine->id)->where('state', 'failed')
            ->where('finished_at', '>=', now()->setTimestamp($told)->subHours(self::LATE_AFTER_HOURS[$machine->backup_schedule] ?? 36))->exists();
        if ($maintenance || $said) {
            $this->alerts->resolvedQuietly($machine->workspace, 'backup.caught_up', $subject, $lines, $url, 'Open backups', self::about($machine));

            return 0;
        }
        $this->alerts->notify($machine->workspace, 'backup.caught_up', $subject, $lines, $url, false, 'Open backups', self::about($machine));

        return 1;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function off(Machine $machine, array &$state, bool $maintenance): int
    {
        if ($machine->backup_asked_at !== null || ! self::isOff($machine)) {
            unset($state['backup_off']);

            return 0;
        }
        $state['backup_off'] ??= now()->getTimestamp();
        if ($maintenance || ! $machine->isOnline() || now()->getTimestamp() - $state['backup_off'] < self::ASK_AFTER_HOURS * 3600) {
            return 0;
        }

        unset($state['backup_off']);
        $machine->forceFill(['backup_asked_at' => now()])->saveQuietly();
        $this->alerts->notify($machine->workspace, 'backup.off', "{$machine->name} has no backups", [
            'It runs '.self::holds($machine).'. If its disk fails or someone deletes the wrong thing, there’s nothing to restore from.',
            'Choose where backups go, an S3 bucket or another of your machines, and ServerOS copies everything there every day.',
        ], $machine->workspace->url('/backups'), true, 'Turn on backups', self::about($machine));

        return 1;
    }

    /** @return array{machine: array{id: int, name: string}} */
    private static function about(Machine $machine): array
    {
        return ['machine' => ['id' => $machine->id, 'name' => $machine->name]];
    }
}
