<?php

namespace App\Support\Audit;

use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Machines\PackageUpdates;
use Throwable;

/**
 * What came of a deploy, an update or a restore, in the record next to who started it. Activity
 * notes a job when it's asked for; this notes how it ended, so the timeline an auditor reads says
 * both "deployed" and "the deploy finished" (or failed), with how long it took.
 */
final class JobOutcomes
{
    private const array DEPLOYS = ['deploy', 'release', 'rollback'];

    public static function record(DaemonJob $job): void
    {
        try {
            match (true) {
                in_array($job->kind, self::DEPLOYS, true) => self::deploy($job),
                in_array($job->kind, ['package_updates', ...PackageUpdates::INSTALL_KINDS], true) => self::updates($job),
                $job->kind === 'restore' => self::restore($job),
                default => null,
            };
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function deploy(DaemonJob $job): void
    {
        // Stopped by a person, which they're in the record for already.
        if ($job->state === 'cancelled') {
            return;
        }
        $machine = $job->machine;
        $ok = $job->state === 'succeeded';
        $commit = is_array($job->result) && is_string($job->result['commit'] ?? null) ? substr($job->result['commit'], 0, 7) : null;

        Activity::system($machine->workspace_id, $ok ? 'service.deploy_done' : 'service.deploy_failed', self::serviceName($machine, $job->service), $machine, array_filter([
            'job' => $job->id,
            'kind' => $job->kind === 'deploy' ? null : $job->kind,
            'commit' => $commit,
            'seconds' => self::seconds($job),
            'error' => $ok ? null : self::error($job),
        ], fn ($v) => $v !== null && $v !== ''));
    }

    private static function updates(DaemonJob $job): void
    {
        $spec = is_array($job->command['job'] ?? null) ? $job->command['job'] : [];
        // A check for updates installs nothing.
        if ($job->kind === 'package_updates' && ! (bool) ($spec['apply'] ?? false)) {
            return;
        }
        if ($job->state === 'cancelled') {
            return;
        }
        $machine = $job->machine;
        $ok = $job->state === 'succeeded';
        $packages = self::packages($job, $spec);

        Activity::system($machine->workspace_id, $ok ? 'machine.update_done' : 'machine.update_failed', null, $machine, array_filter([
            'job' => $job->id,
            'count' => $packages === [] ? null : count($packages),
            'packages' => $packages === [] ? null : array_slice($packages, 0, 50),
            'security_only' => (bool) ($spec['security_only'] ?? false) ?: null,
            'seconds' => self::seconds($job),
            'error' => $ok ? null : self::error($job),
        ], fn ($v) => $v !== null && $v !== ''));
    }

    private static function restore(DaemonJob $job): void
    {
        // A failed restore is recorded by BackupRunner already.
        if ($job->state !== 'succeeded') {
            return;
        }
        $backup = Backup::query()->where('restore_job_id', $job->id)->first();
        $machine = $job->machine;

        Activity::system($machine->workspace_id, 'backup.restore_done', $backup->service_name ?? self::serviceName($machine, $job->service), $machine, array_filter([
            'job' => $job->id,
            'backup' => $backup?->id,
            'taken' => $backup?->created_at?->toIso8601String(),
            'seconds' => self::seconds($job),
        ], fn ($v) => $v !== null));
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    private static function packages(DaemonJob $job, array $spec): array
    {
        $installed = is_array($job->result) ? ($job->result['installed'] ?? null) : null;
        $names = match (true) {
            is_array($installed) && array_is_list($installed) => $installed,
            is_array($installed) => array_keys($installed),
            is_array($spec['packages'] ?? null) => $spec['packages'],
            default => [],
        };

        return array_values(array_unique(array_map(
            fn ($name) => mb_substr(explode('=', (string) (is_array($name) ? ($name['name'] ?? '') : $name))[0], 0, 120),
            array_filter($names, fn ($name) => is_string($name) || (is_array($name) && is_string($name['name'] ?? null))),
        )));
    }

    public static function serviceName(Machine $machine, ?string $key): ?string
    {
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (is_array($service) && ($service['key'] ?? null) === $key && is_string($service['name'] ?? null)) {
                return $service['name'];
            }
        }

        return $key;
    }

    private static function seconds(DaemonJob $job): ?int
    {
        return $job->created_at !== null && $job->finished_at !== null
            ? max(0, (int) $job->created_at->diffInSeconds($job->finished_at))
            : null;
    }

    private static function error(DaemonJob $job): ?string
    {
        $message = is_array($job->error) ? ($job->error['message'] ?? null) : null;

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : match ($job->state) {
            'timed_out' => 'It took too long.',
            'refused' => 'The machine didn’t take the job.',
            default => null,
        };
    }
}
