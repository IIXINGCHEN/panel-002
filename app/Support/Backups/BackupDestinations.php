<?php

namespace App\Support\Backups;

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\Storage\BackupStorage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Adding, checking and removing backup destinations, the same way from the
 * Backups page, the API and MCP.
 */
class BackupDestinations
{
    /** Adds, edits and checks one person can make in a minute, all together. */
    public const PER_MINUTE = 20;

    public function __construct(
        private readonly S3Probe $probe,
        private readonly BackupReceivers $receivers,
        private readonly DaemonJobQueue $queue,
        private readonly BackupStorage $storage,
    ) {}

    /**
     * Checks an S3 bucket's fields and that it takes a test upload. A blank
     * secret keeps the current one when editing.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $current
     * @return array{name: string, settings: array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string}}
     *
     * @throws ValidationException with a `probe` error when the bucket turns the upload down
     */
    public function s3(array $input, ?array $current = null): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:60'],
            'endpoint' => ['required', 'string', 'max:253'],
            'region' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/i'],
            'bucket' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/'],
            'access_key' => ['required', 'string', 'max:200'],
            'secret_key' => [$current === null ? 'required' : 'nullable', 'string', 'max:200'],
            'path_style' => ['boolean'],
            'prefix' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\/-]*$/'],
        ])->validate();

        $endpoint = strtolower((string) preg_replace('#^https?://#i', '', rtrim(trim($data['endpoint']), '/')));
        if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}(?::\d+)?$/', $endpoint)) {
            throw ValidationException::withMessages(['endpoint' => 'Use the storage endpoint\'s host, like s3.eu-west-2.amazonaws.com.']);
        }
        // The Host header never carries the default port, so the signature mustn't either.
        $endpoint = (string) preg_replace('/:443$/', '', $endpoint);

        $settings = [
            'endpoint' => $endpoint,
            'region' => strtolower($data['region']),
            'bucket' => $data['bucket'],
            'access_key' => trim($data['access_key']),
            'secret_key' => filled($data['secret_key'] ?? null) ? trim($data['secret_key']) : (string) ($current['secret_key'] ?? ''),
            'path_style' => (bool) ($data['path_style'] ?? false),
            'prefix' => trim((string) ($data['prefix'] ?? ''), '/'),
        ];

        if (($problem = $this->probe->check($settings)) !== null) {
            throw ValidationException::withMessages(['probe' => $problem]);
        }

        return ['name' => trim($data['name']), 'settings' => $settings];
    }

    /**
     * Whether an edit sends backups to another bucket or folder, not only
     * there with other keys.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function elsewhere(array $before, array $after): bool
    {
        return array_any(['endpoint', 'bucket', 'prefix'], fn (string $key) => ($before[$key] ?? '') !== ($after[$key] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function addS3(Workspace $workspace, array $input): BackupDestination
    {
        $data = $this->s3($input);
        $destination = new BackupDestination(['type' => 's3', 'name' => $data['name'], 'settings' => $data['settings']]);
        $destination->workspace_id = $workspace->id;
        $destination->save();

        return $destination;
    }

    /**
     * Sets another machine up to take backups over SFTP.
     *
     * @throws ValidationException with a `machine_id` error when the machine can't take the work
     */
    public function addMachine(Workspace $workspace, string $name, Machine $machine, User $by): BackupDestination
    {
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw ValidationException::withMessages(['machine_id' => $reason]);
        }

        $destination = new BackupDestination(['type' => 'machine', 'name' => trim($name), 'machine_id' => $machine->id]);
        $destination->workspace_id = $workspace->id;
        $destination->save();
        $this->receivers->setUp($destination, $by);

        return $destination;
    }

    /**
     * Backs these machines up here every day. Only ones without a schedule:
     * a machine that backs up somewhere already keeps its own settings, and
     * one that takes the backups can't keep its own.
     *
     * @param  list<int>  $ids
     * @return list<string> the machines it turned on, by name
     */
    public function cover(BackupDestination $destination, array $ids, User $by): array
    {
        $names = [];
        foreach ($destination->workspace->machines()->whereKey($ids)->where('backup_schedule', 'off')->orderBy('name')->get() as $machine) {
            if ($machine->id === $destination->machine_id) {
                continue;
            }
            $destinationKeep = BackupRunner::destinationKeepAfter($machine, $destination);
            $machine->forceFill([
                'backup_destination_id' => $destination->id,
                'backup_schedule' => 'daily',
                'backup_destination_keep' => $destinationKeep,
                'backup_destination_keep_for' => $destinationKeep === null ? null : $destination->keepKey(),
            ]);
            $keepChanged = $machine->isDirty(['backup_destination_keep', 'backup_destination_keep_for']);
            $machine->save();
            Activity::record($destination->workspace, 'backups.schedule', $machine->name, $machine, $by, [
                'schedule' => 'daily',
                'destination' => $destination->name,
                ...($keepChanged ? ['destinationKeep' => $destinationKeep ?? 'all'] : []),
            ]);
            $names[] = $machine->name;
        }

        return $names;
    }

    /**
     * Why backups can't go there right now, or null when they can. A bucket
     * gets a test upload; a machine is checked for being set up and online.
     * A bucket's endpoint is never named.
     */
    public function check(BackupDestination $destination): ?string
    {
        if ($destination->type === 's3') {
            $s = $destination->settings ?? [];
            $endpoint = (string) ($s['endpoint'] ?? '');
            $problem = $this->probe->check([
                'endpoint' => $endpoint,
                'region' => (string) ($s['region'] ?? ''),
                'bucket' => (string) ($s['bucket'] ?? ''),
                'access_key' => (string) ($s['access_key'] ?? ''),
                'secret_key' => (string) ($s['secret_key'] ?? ''),
                'path_style' => (bool) ($s['path_style'] ?? false),
                'prefix' => (string) ($s['prefix'] ?? ''),
            ]);

            // The answer never shows the endpoint, as destination lists don't.
            return $problem === null || $endpoint === '' ? $problem : str_ireplace($endpoint, 'the storage endpoint', $problem);
        }

        $machine = $destination->machine;

        return match (true) {
            $machine === null => 'The machine that took these backups was removed.',
            $destination->status === 'setting_up' => "{$machine->name} is still being set up to take backups.",
            $destination->status === 'failed' => $destination->status_message ?? "Setting {$machine->name} up to take backups failed.",
            default => $this->queue->unavailable($machine),
        };
    }

    /**
     * Removes a destination. Machines that used it stop backing up, and its
     * key stops working on the machine that took its backups. Backups
     * already there are left alone.
     */
    public function remove(BackupDestination $destination, User $by): void
    {
        $destination->machines()->update(['backup_schedule' => 'off']);
        $receiver = $destination->type === 'machine' ? $destination->machine : null;
        $this->storage->destinationRemoved($destination);
        $destination->delete();
        if ($receiver !== null) {
            $this->receivers->sync($receiver, $by);
        }
    }

    /**
     * Counts one add, edit or check by this person in this workspace, from the
     * Backups page, the API and MCP alike, since each can mean a test upload.
     * Returns the seconds to wait once they've had 20 in a minute, or null.
     * The count goes up before it's compared, so requests sent at the same
     * moment can't all get in under the limit.
     */
    public static function throttle(Workspace $workspace, User $user): ?int
    {
        $key = "backup-destinations:{$workspace->id}:{$user->id}";

        return RateLimiter::hit($key, 60) > self::PER_MINUTE ? max(1, RateLimiter::availableIn($key)) : null;
    }

    /** Shows the end of an access key so people can tell keys apart, never the whole of it. */
    public static function maskKey(string $key): string
    {
        return strlen($key) >= 12 ? '…'.substr($key, -4) : '…';
    }
}
