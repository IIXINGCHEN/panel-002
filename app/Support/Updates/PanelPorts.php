<?php

namespace App\Support\Updates;

use App\Http\Controllers\WorkspaceDomainController;
use App\Jobs\ReleaseSharingDeploys;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\PanelPortShare;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Edition;
use App\Support\Health\JobAlerts;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Ports 80 and 443 on the server a self-hosted panel runs on. The panel has
 * them after an install, so an app there can't have an address. The first
 * deploy that needs one asks the server to share them (serveros-panel
 * share-ports, run by its updater every minute) and waits here until it has.
 */
final class PanelPorts
{
    public const HOST = 'panel-ports:host';

    /** The phase of a deploy that waits for the ports, and of its error when they couldn't be shared. */
    public const PHASE = 'sharing';

    private const PICKED_UP_MINUTES = 10;

    private const FINISHED_MINUTES = 20;

    private const RECONNECT_MINUTES = 5;

    /** What the server says about itself each time its updater asks for work. */
    public static function report(string $machine, string $state): void
    {
        $before = self::host();
        Cache::forever(self::HOST, ['machine' => strtolower($machine), 'state' => $state]);

        if ($state !== 'shared' || $before['state'] === 'shared') {
            return;
        }
        // Shared by hand on the server: whatever was asked for here is done too.
        $share = self::pending();
        if ($share !== null) {
            self::finish($share);
        } elseif (($here = Machine::query()->where('uid', strtolower($machine))->first()) !== null) {
            self::settle($here);
        }
    }

    /** @return array{machine: string, state: string} */
    private static function host(): array
    {
        $host = Cache::get(self::HOST);

        return [
            'machine' => is_string($host['machine'] ?? null) ? $host['machine'] : '',
            'state' => is_string($host['state'] ?? null) ? $host['state'] : '',
        ];
    }

    /** Whether the panel runs on this machine: its server says which one it is. */
    public static function runsOn(Machine $machine): bool
    {
        return Edition::selfHosted() && (bool) config('serveros.install.docker')
            && $machine->uid !== null && self::host()['machine'] === strtolower($machine->uid);
    }

    /** The panel and the apps on this machine share the ports already, through its Caddy. */
    public static function shared(Machine $machine): bool
    {
        return self::runsOn($machine) && self::host()['state'] === 'shared';
    }

    /** Only the panel is in the way of an address here, and its server can share the ports. */
    public static function shareable(Machine $machine): bool
    {
        return self::runsOn($machine) && self::host()['state'] === 'ok';
    }

    /** Whether this person's deploy can have the ports shared: it takes the panel offline for a moment. */
    public static function canShare(Machine $machine, ?User $user): bool
    {
        return self::shareable($machine) && PanelUpdates::updaterSeen()
            && (self::pending() !== null || Edition::installAdmin($user, $machine->workspace));
    }

    /**
     * Whether a job has an address that needs the ports: with None as the
     * reverse proxy, something else serves it.
     *
     * @param  array<string, mixed>  $job
     */
    public static function needed(Machine $machine, array $job): bool
    {
        return ($job['domains'] ?? []) !== [] && ($job['proxy'] ?? $machine->proxy) !== 'none';
    }

    /** The name of the panel's own that this one is, or is under, on the panel's machine. */
    public static function ownName(Machine $machine, string $domain): ?string
    {
        return ! self::runsOn($machine) ? null
            : self::nameAbove($domain) ?? (WorkspaceDomainController::serves(strtolower($domain)) ? $domain : null);
    }

    /** The panel's address this name is at or under, where browsers would send an app the panel's cookies. */
    public static function nameAbove(string $domain): ?string
    {
        foreach ([config('app.domain'), config('session.domain')] as $name) {
            $name = is_string($name) ? strtolower(ltrim($name, '.')) : '';
            if ($name !== '' && str_ends_with('.'.strtolower($domain), '.'.$name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Queue a deploy that goes to the machine once the ports are shared.
     *
     * @param  array<string, mixed>  $job
     *
     * @throws RuntimeException
     */
    public static function deploy(DaemonJobQueue $queue, Machine $machine, User $user, array $job): DaemonJob
    {
        $record = $queue->deploy($machine, $user, $job, hold: true);
        self::hold($record, $user);

        return $record;
    }

    public static function hold(DaemonJob $record, User $user): void
    {
        $record->forceFill([
            'held' => true,
            'phase' => self::PHASE,
            'log' => ['Setting this server up to share ports 80 and 443.'],
        ])->save();
        self::lock()->block(10, function () use ($record, $user) {
            if (self::pending() === null) {
                PanelPortShare::query()->create(['machine_id' => $record->machine_id, 'requested_by' => $user->id]);
            }
        });
    }

    public static function pending(): ?PanelPortShare
    {
        return PanelPortShare::query()->whereIn('status', [PanelPortShare::REQUESTED, PanelPortShare::RUNNING])->oldest('id')->first();
    }

    /** Hand the server the request to share the ports, if there is one and it still can. */
    public static function claim(): bool
    {
        self::expireStale();
        $share = PanelPortShare::query()->where('status', PanelPortShare::REQUESTED)->oldest('id')->first();
        if ($share === null) {
            return false;
        }
        $machine = $share->machine;
        if ($machine === null || ! self::shareable($machine)) {
            self::fail($share, __('This server can’t share the ports any more.'));

            return false;
        }

        return PanelPortShare::query()->whereKey($share->id)->where('status', PanelPortShare::REQUESTED)
            ->update(['status' => PanelPortShare::RUNNING, 'started_at' => now(), 'updated_at' => now()]) === 1;
    }

    public static function finish(PanelPortShare $share): void
    {
        $share->update(['status' => PanelPortShare::DONE, 'error' => null, 'finished_at' => now()]);
        Cache::forever(self::HOST, [...self::host(), 'state' => 'shared']);
        $machine = $share->machine;
        if ($machine === null) {
            return;
        }
        Activity::system($machine->workspace, 'panel.ports_shared', 'ServerOS', $machine);
        self::settle($machine);
    }

    public static function fail(PanelPortShare $share, string $error): void
    {
        $error = Str::ucfirst(mb_substr($error, 0, 500));
        $share->update(['status' => PanelPortShare::FAILED, 'error' => $error, 'finished_at' => now()]);
        $machine = $share->machine;
        if ($machine === null) {
            return;
        }
        Activity::system($machine->workspace, 'panel.ports_failed', 'ServerOS', $machine, ['error' => $error]);
        foreach (self::waiting($machine) as $job) {
            $job->forceFill([
                'held' => false,
                'state' => 'failed',
                'error' => ['phase' => self::PHASE, 'message' => $error],
                'finished_at' => now(),
            ])->save();
            app(JobAlerts::class)->deployFinished($job);
        }
    }

    /** The last inventory still has the panel on the ports: forget that, then send what waited. */
    private static function settle(Machine $machine): void
    {
        $inventory = $machine->inventory;
        if (is_array($inventory['listeners'] ?? null)) {
            $inventory['listeners'] = array_values(array_filter(
                $inventory['listeners'],
                fn ($l) => ! is_array($l) || ! in_array((int) ($l['port'] ?? 0), [80, 443], true),
            ));
            $machine->forceFill(['inventory' => $inventory])->saveQuietly();
        }
        ReleaseSharingDeploys::dispatch($machine->id);
    }

    /**
     * Send the deploys that waited for the ports, once the machine is back:
     * its connection goes through the panel, which has just restarted.
     *
     * @return bool whether there's nothing left to send
     */
    public static function release(Machine $machine, DaemonJobQueue $queue): bool
    {
        if (! self::shared($machine) || self::pending() !== null) {
            return true;
        }

        return (bool) self::lock()->get(function () use ($machine, $queue) {
            $waiting = self::waiting($machine);
            $since = PanelPortShare::query()->where('status', PanelPortShare::DONE)->latest('id')->value('finished_at');
            $since = $since === null ? now()->subMinute() : now()->parse($since);
            if ($waiting->isEmpty()) {
                return true;
            }
            if (($machine->last_seen_at === null || $machine->last_seen_at->lte($since)) && $since->gt(now()->subMinutes(self::RECONNECT_MINUTES))) {
                return false;
            }
            foreach ($waiting as $job) {
                $queue->release($job, 'The server is ready: starting now.');
            }
            if (($user = $waiting->first()->user) !== null) {
                $queue->rescan($machine, $user);
            }

            return true;
        });
    }

    /** Every minute: give up on a share nobody finished, and send what a lost queue job left waiting. */
    public static function sweep(DaemonJobQueue $queue): void
    {
        self::expireStale();
        $machines = DaemonJob::query()->where('held', true)->where('state', 'queued')->where('phase', self::PHASE)->distinct()->pluck('machine_id');
        foreach (Machine::query()->whereKey($machines)->get() as $machine) {
            self::release($machine, $queue);
        }
    }

    private static function expireStale(): void
    {
        $share = self::pending();
        if ($share === null) {
            return;
        }
        if ($share->status === PanelPortShare::RUNNING) {
            if ($share->started_at?->lt(now()->subMinutes(self::FINISHED_MINUTES))) {
                self::fail($share, __('The server didn’t finish. See /var/log/serveros-panel-update.log on it.'));
            }

            return;
        }
        // The updater does one thing at a time, and an update of the panel can come first.
        $updating = PanelUpdate::query()->where('status', PanelUpdate::RUNNING)->exists();
        if (! $updating && $share->created_at->lt(now()->subMinutes(self::PICKED_UP_MINUTES))) {
            self::fail($share, __('The server didn’t pick this up. Run “sudo serveros-panel share-ports” on it, then deploy again.'));
        }
    }

    /** @return Collection<int, DaemonJob> */
    private static function waiting(Machine $machine): Collection
    {
        return DaemonJob::query()->where('machine_id', $machine->id)->where('held', true)
            ->where('state', 'queued')->where('phase', self::PHASE)->oldest()->get();
    }

    private static function lock(): Lock
    {
        return Cache::lock('panel-ports', 30);
    }
}
