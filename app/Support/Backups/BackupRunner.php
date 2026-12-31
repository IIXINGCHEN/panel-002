<?php

namespace App\Support\Backups;

use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\DeployFailure;
use App\Support\Health\JobAlerts;
use App\Support\Machines\MachineName;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackupRunner
{
    private const int TIMEOUT_SECS = 6 * 3600;

    /** What a machine keeps of each service when nobody chose, and what daemons that can't be told keep. */
    public const int KEPT_ON_MACHINE = 7;

    public const int FEWEST_KEPT = 2;

    public const int MOST_KEPT = 90;

    public const int PRE_DEPLOYS_KEPT = 3;

    /**
     * The phases a backup_to job fails in before its snapshot counts on the
     * machine: the panel's own refusal, working out how to copy the service,
     * the disk check, and the dump and its checksum, which fail before the
     * machine records the snapshot. A failure in any later phase may have
     * left one.
     */
    private const array BEFORE_SNAPSHOT = ['queue', 'backup', 'prepare', 'disk', 'dump', 'checksum'];

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /** How many backups of each service the machine keeps to restore from. */
    public static function keeps(Machine $machine): int
    {
        return DaemonJobQueue::canChooseBackupKeep($machine)
            ? max(self::FEWEST_KEPT, min(self::MOST_KEPT, (int) ($machine->backup_keep ?? self::KEPT_ON_MACHINE)))
            : self::KEPT_ON_MACHINE;
    }

    /**
     * How many of the newest backups of a service can be restored. A daemon
     * that always keeps 7 takes its pre-restore snapshot before it reads the
     * backup, and that snapshot prunes the oldest one kept: restoring it
     * would delete it first. A daemon that can be told how many to keep
     * leaves the backup being restored alone.
     */
    public static function restorable(Machine $machine): int
    {
        return DaemonJobQueue::canChooseBackupKeep($machine) ? self::keeps($machine) : self::KEPT_ON_MACHINE - 1;
    }

    /**
     * Whether the backup can't be restored because it's no longer on the
     * machine, or is the oldest one there: the reason, or null.
     *
     * @param  list<array{id: int, listed: bool}>  $counted  what counts toward those the machine keeps of the service, from self::counted()
     */
    private static function notRestorable(Backup $backup, array $counted): ?string
    {
        $listed = fn (array $rows) => array_column(array_filter($rows, fn (array $row) => $row['listed']), 'id');
        $kept = $listed($counted);
        $restorable = $backup->trigger === 'pre-deploy' ? $kept : $listed(array_slice($counted, 0, self::restorable($backup->machine)));

        return match (true) {
            in_array($backup->id, $restorable, true) => null,
            in_array($backup->id, $kept, true) => "It’s the oldest backup {$backup->machine->name} keeps of this service, and the snapshot taken just before a restore would remove it first. Restore a newer one.",
            default => self::notKept($backup),
        };
    }

    /**
     * Sets how many backups of each service the machine keeps. A higher
     * number doesn't bring back the ones already removed, so for each
     * service the oldest one still there is remembered, and nothing older
     * counts as kept.
     */
    public static function keep(Machine $machine, int $keep): void
    {
        if ($keep > self::keeps($machine)) {
            $services = Backup::query()->where('machine_id', $machine->id)->where('trigger', '!=', 'pre-deploy')->distinct()->pluck('service');
            self::keptFrom($machine, $services->mapWithKeys(fn (string $service) => [$service => self::oldestCounted($machine, $service)])->filter()->all());
        }
        $machine->backup_keep = $keep;
    }

    /**
     * Why the machine can't keep fewer backups yet, or null. A daemon from
     * before it could be told how many to keep counted failed uploads too,
     * and nothing on the machine tells those apart from good ones, so a
     * lower number could keep them and remove the only backup that worked.
     * Once a backup of the service works on a daemon that was sent the
     * number, it's the newest one kept, and it stays.
     */
    public static function cannotKeepFewer(Machine $machine): ?string
    {
        $keys = array_column($machine->backupableServices(), 'key');
        if ($keys === []) {
            return null;
        }

        $waiting = Backup::query()->where('machine_id', $machine->id)->whereIn('service', $keys)
            ->where('state', 'succeeded')->whereNotNull('snapshot')->where('trigger', '!=', 'pre-deploy')
            ->selectRaw('service, max(service_name) as name')
            ->selectRaw('max(case when daemon_job_id is not null then id end) as newest_run')
            ->selectRaw('max(case when daemon_job_id is not null and keep is not null then id end) as newest_sent')
            ->groupBy('service')->toBase()->get()
            ->first(fn (object $row) => $row->newest_run === null || (int) $row->newest_run !== (int) $row->newest_sent);

        if ($waiting === null) {
            return null;
        }
        $why = 'Back up :service once more before :machine keeps fewer. Its daemon can’t tell failed uploads from before its update apart from good ones, so a lower number now could remove the only backup that worked.';
        $values = ['service' => (string) $waiting->name, 'machine' => $machine->name];

        return is_string($line = __($why, $values)) ? $line : strtr($why, [':service' => $values['service'], ':machine' => $values['machine']]);
    }

    /** The oldest of what counts toward the service's backups the machine keeps now, or toward the newest $upTo of them. */
    private static function oldestCounted(Machine $machine, string $service, ?int $upTo = null): ?int
    {
        $ids = array_column(self::counted($machine, $service, false, $upTo), 'id');

        return $ids === [] ? null : min($ids);
    }

    /**
     * Remembers, per service, the oldest backup still on the machine. It
     * only ever moves forward, and is merged under a row lock, so two jobs
     * finishing at once for different services both keep theirs.
     *
     * @param  array<string, int>  $from
     */
    private static function keptFrom(Machine $machine, array $from): void
    {
        if ($from === []) {
            return;
        }

        DB::transaction(function () use ($machine, $from) {
            $raw = DB::table('machines')->where('id', $machine->id)->lockForUpdate()->value('backup_kept_from');
            $merged = is_string($raw) && is_array($stored = json_decode($raw, true)) ? $stored : [];
            foreach ($from as $service => $id) {
                $merged[$service] = max((int) ($merged[$service] ?? 0), $id);
            }
            DB::table('machines')->where('id', $machine->id)->update(['backup_kept_from' => json_encode($merged)]);
            $machine->forceFill(['backup_kept_from' => $merged])->syncOriginalAttribute('backup_kept_from');
        });
    }

    /**
     * A job queued before the machine was told to keep more still prunes to
     * the number it carried, so only that many of the service's backups
     * stay: the ones before them are gone even at the higher number.
     */
    private static function prunedBy(DaemonJob $job, Machine $machine, string $service): void
    {
        $sent = $job->command['job']['keep'] ?? null;
        if (is_int($sent) && $sent < self::keeps($machine) && ($oldest = self::oldestCounted($machine, $service, $sent)) !== null) {
            self::keptFrom($machine, [$service => $oldest]);
        }
    }

    /**
     * The number to keep, for the daemon's backup, restore and rollback
     * jobs: nothing for a daemon that always keeps 7 (it would ignore it
     * anyway).
     *
     * @return array{keep?: int}
     */
    public static function keepFor(Machine $machine): array
    {
        return DaemonJobQueue::canChooseBackupKeep($machine) ? ['keep' => self::keeps($machine)] : [];
    }

    /**
     * How many of each service's backups the machine's destination keeps, or
     * null for all of them: nobody chose a number, or it can't be kept there.
     */
    public static function destinationKeeps(Machine $machine, ?BackupDestination $destination = null): ?int
    {
        $destination ??= $machine->backupDestination;
        $keep = $machine->backup_destination_keep;

        return $keep === null
            || $machine->backup_destination_keep_for === null
            || $destination === null
            || $machine->backup_destination_keep_for !== $destination->keepKey()
            || self::cannotKeepAtDestination($machine, $destination) !== null
            ? null
            : max(self::FEWEST_KEPT, min(self::MOST_KEPT, $keep));
    }

    /**
     * The number to save when the machine's destination may have changed: a
     * number chosen for one destination never removes backups at another.
     */
    public static function destinationKeepAfter(Machine $machine, ?BackupDestination $destination): ?int
    {
        if ($destination === null) {
            return null;
        }

        return $destination->id === $machine->backup_destination_id
            && $machine->backup_destination_keep_for === $destination->keepKey()
            ? $machine->backup_destination_keep
            : null;
    }

    /** Why the destination can't keep only a number of the machine's backups, or null. */
    public static function cannotKeepAtDestination(Machine $machine, ?BackupDestination $destination): ?string
    {
        return match (true) {
            $destination?->type !== 's3' => 'Only an S3 bucket can keep a set number of backups. Everywhere else keeps them all.',
            ! DaemonJobQueue::canKeepAtDestination($machine) => "{$machine->name}’s daemon can’t remove backups at the destination yet, so all of them stay. Update its daemon to choose a number.",
            default => null,
        };
    }

    public function unavailable(Machine $machine): ?string
    {
        $destination = $machine->backupDestination;

        return match (true) {
            $destination === null => 'Choose where its backups go first.',
            $destination->status !== 'ready' => "{$destination->name} isn't ready yet.",
            $destination->machine_id === $machine->id => 'A machine can\'t keep its own backups; pick somewhere else.',
            $machine->backupableServices() === [] => self::nothingToBackUp($machine),
            default => $this->queue->unavailable($machine),
        };
    }

    private static function nothingToBackUp(Machine $machine): string
    {
        $managed = array_filter($machine->inventory['services'] ?? [], fn ($s) => is_array($s) && ($s['details']['managed'] ?? null) === 'true');

        return $managed === []
            ? 'Nothing on it is managed by ServerOS yet. Deploy or adopt a service first.'
            : 'Nothing ServerOS manages on it has data to back up. Deploy or adopt an app or database first.';
    }

    /**
     * Where the machine's new backups go at the destination: a folder with
     * its name, to find it by, and the id its daemon enrolled with, so two
     * machines with one name never share it. Backups from before the id was
     * in it stay in the folder with only the name; each one's `location`
     * says where it is. The name is cut to fit a folder name (255 bytes).
     */
    private static function prefix(Machine $machine, BackupDestination $destination): string
    {
        $folder = trim(mb_strcut(MachineName::clean($machine->name), 0, 200)).'-'.$machine->uid;

        return trim(($destination->settings['prefix'] ?? '').'/'.$machine->workspace->slug.'/'.$folder, '/');
    }

    /**
     * @param  string|null  $only  back up just this service
     *
     * @throws RuntimeException
     */
    public function run(Machine $machine, User $user, string $trigger, ?string $only = null): int
    {
        if (($reason = $this->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
        }

        /** @var BackupDestination $destination */
        $destination = $machine->backupDestination;
        $prefix = self::prefix($machine, $destination);
        $destinationKeep = self::destinationKeeps($machine, $destination);
        $started = 0;

        foreach ($machine->backupableServices() as $service) {
            if ($only !== null && $service['key'] !== $only) {
                continue;
            }
            $backup = $machine->backups()->create([
                'backup_destination_id' => $destination->id,
                'service' => $service['key'],
                'service_name' => $service['name'] ?? $service['key'],
                'trigger' => $trigger,
                'keep' => self::keepFor($machine)['keep'] ?? null,
                'state' => 'queued',
            ]);

            try {
                $job = $this->queue->queue($machine, $user, 'backup_to', [
                    'type' => 'backup_to',
                    'service' => $service['key'],
                    'reason' => $trigger,
                    'prefix' => $prefix,
                    ...self::keepFor($machine),
                    // Counts and removes only this machine's backups under
                    // the prefix above, so never ones in its old folder.
                    ...($destinationKeep === null ? [] : ['destination_keep' => $destinationKeep]),
                    'destination' => $destination->forDaemon(),
                ], $service['key'], self::TIMEOUT_SECS);
                $backup->forceFill(['daemon_job_id' => $job->id])->save();
                $started++;
            } catch (RuntimeException $e) {
                $backup->forceFill(['state' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()])->save();
                app(JobAlerts::class)->backupFinished($backup);
            }
        }

        return $started;
    }

    /**
     * The daemon's message, then the dump tool's own most telling line from the end of its output, so a
     * failure says why and not only "pg_dumpall exited 2".
     */
    private static function withToolLine(string $message, DaemonJob $job): string
    {
        $tail = is_array($job->error) && is_array($job->error['output_tail'] ?? null) ? $job->error['output_tail'] : [];
        $line = DeployFailure::keyLine($tail);

        return $line === null || str_contains($message, $line) ? $message : "{$message}: {$line}";
    }

    public static function record(DaemonJob $job): void
    {
        $backup = Backup::query()->where('daemon_job_id', $job->id)->first();
        if ($backup === null) {
            return;
        }

        $error = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';
        $state = match ($job->state) {
            'queued', 'running' => $job->state,
            'succeeded' => 'succeeded',
            default => str_contains($error, 'keeps no data outside its container')
                || str_contains($error, 'does not know how to snapshot') ? 'skipped' : 'failed',
        };

        $newlyFailed = $state === 'failed' && $backup->state !== 'failed';
        $newlyFinished = in_array($state, ['succeeded', 'failed'], true) && $backup->state !== $state;

        $backup->forceFill([
            'state' => $state,
            'snapshot' => is_string($job->result['snapshot'] ?? null) ? mb_substr($job->result['snapshot'], 0, 80) : $backup->snapshot,
            'bytes' => is_numeric($job->result['bytes'] ?? null) ? (int) $job->result['bytes'] : $backup->bytes,
            'location' => is_string($job->result['location'] ?? null) ? substr($job->result['location'], 0, 1000) : $backup->location,
            'error' => $state === 'failed' ? substr(self::withToolLine($error ?: 'The backup failed.', $job), 0, 1000) : null,
            'failed_after_snapshot' => $state === 'failed' && self::failedAfterSnapshot($job),
            'prune_error' => is_string($job->result['destination_prune_failed'] ?? null) ? mb_substr($job->result['destination_prune_failed'], 0, 1000) : null,
            'finished_at' => in_array($state, ['succeeded', 'failed', 'skipped'], true) ? now() : null,
        ])->save();

        if ($state === 'succeeded') {
            $backup->machine->forceFill(['last_backup_at' => now()])->save();
            self::recordRemoved($backup, $job->result['removed_at_destination'] ?? null);
        }
        if ($newlyFinished) {
            self::prunedBy($job, $backup->machine, $backup->service);
        }
        if ($newlyFailed) {
            Activity::system($backup->machine->workspace_id, 'backup.failed', $backup->service_name, $backup->machine, ['error' => $backup->error]);
        }
        if ($newlyFinished) {
            app(JobAlerts::class)->backupFinished($backup);
        }
    }

    /**
     * Marks the backups the daemon removed at the destination after this
     * one. They're found by where they were: beside this one, so one with
     * the same snapshot id in another folder isn't taken for it.
     */
    private static function recordRemoved(Backup $backup, mixed $snapshots): void
    {
        $snapshots = array_filter(is_array($snapshots) ? $snapshots : [], fn (mixed $id) => is_string($id) && $id !== '' && $id !== $backup->snapshot);
        if ($snapshots === [] || $backup->location === null || $backup->snapshot === null || ! str_ends_with($backup->location, '/'.$backup->snapshot)) {
            return;
        }
        $folder = substr($backup->location, 0, -strlen($backup->snapshot));

        Backup::query()->where('machine_id', $backup->machine_id)->where('backup_destination_id', $backup->backup_destination_id)
            ->whereIn('location', array_map(fn (string $id) => $folder.$id, array_values($snapshots)))
            ->whereNull('removed_from_destination_at')
            ->update(['removed_from_destination_at' => now()]);
    }

    /**
     * Whether a failed job may have left a snapshot on the machine. A daemon
     * that wasn't sent a number counts that one toward those kept, as it
     * can't tell a failed upload from a good one. A refused job, or one that
     * failed before its snapshot, left nothing.
     */
    private static function failedAfterSnapshot(DaemonJob $job): bool
    {
        $phase = is_array($job->error) ? ($job->error['phase'] ?? null) : null;

        return $job->state !== 'refused' && ! in_array($phase, self::BEFORE_SNAPSHOT, true);
    }

    public function cannotRestore(Backup $backup): ?string
    {
        $machine = $backup->machine;

        return match (true) {
            $backup->state !== 'succeeded' || $backup->snapshot === null => 'Only a backup that finished can be restored.',
            DaemonJob::query()->where('machine_id', $backup->machine_id)->where('kind', 'restore')->where('service', $backup->service)
                ->whereIn('state', ['queued', 'running'])->exists() => "{$backup->service_name} is being restored now. Wait for it to finish.",
            default => self::notRestorable($backup, self::counted($machine, $backup->service, $backup->trigger === 'pre-deploy'))
                ?? $this->queue->unavailable($machine),
        };
    }

    /**
     * @param  iterable<Backup>  $backups
     * @return array<int, string|null>
     */
    public function cannotRestoreAll(iterable $backups): array
    {
        [$kept, $busy, $offline, $reasons] = [[], null, [], []];

        foreach ($backups as $backup) {
            if ($backup->state !== 'succeeded' || $backup->snapshot === null) {
                $reasons[$backup->id] = 'Only a backup that finished can be restored.';

                continue;
            }
            $key = $backup->machine_id.'|'.$backup->service;
            $group = $key.'|'.($backup->trigger === 'pre-deploy' ? 'deploy' : 'backup');
            $kept[$group] ??= self::counted($backup->machine, $backup->service, $backup->trigger === 'pre-deploy');
            $busy ??= DaemonJob::query()->where('kind', 'restore')->whereIn('state', ['queued', 'running'])
                ->get(['machine_id', 'service'])->map(fn (DaemonJob $j) => $j->machine_id.'|'.$j->service)->all();
            $offline[$backup->machine_id] ??= $this->queue->unavailable($backup->machine) ?? false;

            $reasons[$backup->id] = match (true) {
                in_array($key, $busy, true) => "{$backup->service_name} is being restored now. Wait for it to finish.",
                ($notKept = self::notRestorable($backup, $kept[$group])) !== null => $notKept,
                $offline[$backup->machine_id] !== false => $offline[$backup->machine_id],
                default => null,
            };
        }

        return $reasons;
    }

    /**
     * The backups of a service the machine still has, newest first: the
     * last it keeps, or the last few deploys' snapshots. None from before
     * the oldest it had when told to keep more, which it removed already.
     *
     * @return list<int>
     */
    public static function keptOnMachine(Machine $machine, string $service, bool $preDeploy = false): array
    {
        return array_column(array_filter(self::counted($machine, $service, $preDeploy), fn (array $row) => $row['listed']), 'id');
    }

    /**
     * What counts toward the service's backups the machine keeps, newest
     * first, up to the number it keeps (or $limit), and whether the panel
     * lists each one. The panel lists a backup only once its upload worked,
     * as a daemon sent the number counts them. A daemon that wasn't sent it
     * counted failed uploads as well, since nothing on disk told them apart,
     * so those take a place too, though they can't be restored. A refused
     * job, or one that failed before its snapshot, left nothing and doesn't.
     *
     * @return list<array{id: int, listed: bool}>
     */
    private static function counted(Machine $machine, string $service, bool $preDeploy, ?int $limit = null): array
    {
        $from = $preDeploy ? null : ($machine->backup_kept_from[$service] ?? null);

        return array_values(Backup::query()
            ->where('machine_id', $machine->id)
            ->where('service', $service)
            ->when($preDeploy, fn ($q) => $q->where('trigger', 'pre-deploy'), fn ($q) => $q->where('trigger', '!=', 'pre-deploy'))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('state', 'succeeded')->whereNotNull('snapshot'))
                ->orWhere(fn ($q) => $q->where('state', 'failed')->whereNull('keep')->where('failed_after_snapshot', true)))
            ->when(is_int($from), fn ($q) => $q->where('id', '>=', $from))
            ->latest('id')
            ->limit($limit ?? ($preDeploy ? self::PRE_DEPLOYS_KEPT : self::keeps($machine)))
            ->get(['id', 'state'])
            ->map(fn (Backup $backup) => ['id' => $backup->id, 'listed' => $backup->state === 'succeeded'])
            ->all());
    }

    private static function notKept(Backup $backup): string
    {
        return $backup->trigger === 'pre-deploy'
            ? "It’s no longer kept on {$backup->machine->name}, which keeps the snapshots from the last ".self::PRE_DEPLOYS_KEPT.' deploys.'
            : "It’s no longer kept on {$backup->machine->name}, which keeps the last ".self::keeps($backup->machine).' per service. Restoring from the destination isn’t supported yet.';
    }

    public static function recordPreDeploy(DaemonJob $job): void
    {
        if ($job->state !== 'succeeded') {
            return;
        }

        foreach ($job->result['pre_deploy_snapshots'] ?? [] as $snapshot) {
            if (! is_array($snapshot) || ! is_string($snapshot['service'] ?? null) || ! is_string($snapshot['snapshot'] ?? null)) {
                continue;
            }
            if (Backup::query()->where('daemon_job_id', $job->id)->where('service', $snapshot['service'])->exists()) {
                continue;
            }
            $job->machine->backups()->create([
                'daemon_job_id' => $job->id,
                'service' => $snapshot['service'],
                'service_name' => mb_substr((string) ($snapshot['name'] ?? $snapshot['service']), 0, 255),
                'trigger' => 'pre-deploy',
                'state' => 'succeeded',
            ])->forceFill([
                'snapshot' => mb_substr($snapshot['snapshot'], 0, 80),
                'bytes' => is_numeric($snapshot['bytes'] ?? null) ? (int) $snapshot['bytes'] : null,
                'finished_at' => now(),
            ])->save();
        }
    }

    public static function recordRollback(DaemonJob $job): void
    {
        // Each restore in it prunes to the number the job carried. A failed
        // rollback may have made some of them, so it's counted as if it made
        // them all: the panel never offers a backup the machine removed.
        if (! in_array($job->state, ['queued', 'running'], true)) {
            foreach ($job->command['job']['restore'] ?? [] as $restore) {
                if (is_array($restore) && is_string($restore['service'] ?? null)) {
                    self::prunedBy($job, $job->machine, $restore['service']);
                }
            }
        }
        if ($job->state !== 'succeeded') {
            return;
        }

        foreach ($job->result['restored'] ?? [] as $restored) {
            $safety = is_array($restored) ? ($restored['pre_restore_snapshot'] ?? null) : null;
            if (! is_string($safety) || ! is_string($restored['service'] ?? null)
                || Backup::query()->where('machine_id', $job->machine_id)->where('snapshot', $safety)->exists()) {
                continue;
            }
            $named = Backup::query()->where('machine_id', $job->machine_id)->where('service', $restored['service'])->latest('id')->value('service_name');
            $job->machine->backups()->create([
                'service' => $restored['service'],
                'service_name' => $named ?? $restored['service'],
                'trigger' => 'pre-restore',
                'state' => 'succeeded',
            ])->forceFill(['snapshot' => mb_substr($safety, 0, 80), 'finished_at' => now()])->save();
        }
    }

    public static function currentKey(Backup $backup): string
    {
        $services = array_filter($backup->machine->inventory['services'] ?? [], 'is_array');
        if (! str_starts_with($backup->service, 'docker:') || collect($services)->contains('key', $backup->service)) {
            return $backup->service;
        }

        $byName = collect($services)->first(fn (array $s) => str_starts_with((string) ($s['key'] ?? ''), 'docker:')
            && ltrim((string) ($s['name'] ?? ''), '/') === ltrim($backup->service_name, '/'));

        return is_string($byName['key'] ?? null) ? $byName['key'] : $backup->service;
    }

    /** @throws RuntimeException */
    public function restore(Backup $backup, User $user): DaemonJob
    {
        if (($reason = $this->cannotRestore($backup)) !== null) {
            throw new RuntimeException($reason);
        }

        $service = self::currentKey($backup);
        $job = $this->queue->queue($backup->machine, $user, 'restore', [
            'type' => 'restore',
            'service' => $service,
            'snapshot' => $backup->snapshot,
            ...self::keepFor($backup->machine),
        ], $service, self::TIMEOUT_SECS);

        $backup->forceFill(['restore_job_id' => $job->id, 'restore_state' => 'queued', 'restore_error' => null, 'restored_at' => null])->save();

        return $job;
    }

    public static function recordRestore(DaemonJob $job): void
    {
        $backup = Backup::query()->where('restore_job_id', $job->id)->first();
        if ($backup === null) {
            return;
        }

        $state = match ($job->state) {
            'queued', 'running', 'succeeded' => $job->state,
            default => 'failed',
        };
        $error = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';
        if ($state === 'failed' && str_contains($error, 'not found')) {
            $error = "This backup is no longer kept on {$backup->machine->name}. Restoring from the destination isn’t supported yet.";
        }
        $wasRunning = in_array($backup->restore_state, ['queued', 'running'], true);

        $backup->forceFill([
            'restore_state' => $state,
            'restore_error' => $state === 'failed' ? mb_substr($error ?: 'The restore failed.', 0, 1000) : null,
            'restored_at' => $state === 'succeeded' ? now() : $backup->restored_at,
        ])->save();

        if (! $wasRunning) {
            return;
        }
        if (in_array($state, ['succeeded', 'failed'], true)) {
            self::prunedBy($job, $backup->machine, $backup->service);
        }

        // Only a restore that worked lists its pre-restore snapshot, which is
        // when the daemon starts counting it toward those kept. A failed
        // one's stays on the machine uncounted, so retrying never pushes out
        // the backup being restored.
        $safety = $job->result['pre_restore_snapshot'] ?? null;
        if ($state === 'succeeded' && is_string($safety) && $safety !== '') {
            $backup->machine->backups()->create([
                'service' => is_string($job->service) ? $job->service : $backup->service,
                'service_name' => $backup->service_name,
                'trigger' => 'pre-restore',
                'state' => 'succeeded',
            ])->forceFill(['snapshot' => mb_substr($safety, 0, 80), 'finished_at' => now()])->save();
        }
        if ($state === 'failed') {
            Activity::system($backup->machine->workspace_id, 'backup.restore_failed', $backup->service_name, $backup->machine, ['error' => $backup->restore_error]);
        }
    }

    public static function recordReceiver(DaemonJob $job): void
    {
        $destination = BackupDestination::query()
            ->where('type', 'machine')
            ->where('machine_id', $job->machine_id)
            ->where('status', 'setting_up')
            ->get()
            ->first(fn (BackupDestination $d) => $d->public_key !== null && ($job->command['job']['public_key'] ?? null) === $d->public_key);
        if ($destination === null || in_array($job->state, ['queued', 'running'], true)) {
            return;
        }

        $destination->forceFill($job->state === 'succeeded'
            ? ['status' => 'ready', 'status_message' => null, 'host_key' => is_string($job->result['host_key'] ?? null) ? $job->result['host_key'] : null]
            : ['status' => 'failed', 'status_message' => substr((string) ($job->error['message'] ?? 'Setting up the machine failed.'), 0, 500)],
        )->save();
    }
}
