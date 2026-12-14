<?php

namespace App\Support\Machines;

use App\Http\Controllers\MachineFirewallController;
use App\Mcp\Tools\Deploy\Deploys;
use App\Models\Activity;
use App\Models\AppDeployHook;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\DockerHubApp;
use App\Models\Machine;
use App\Models\MachineMove;
use App\Models\MachineMoveApp;
use App\Models\MachineMoveCopy;
use App\Models\User;
use App\Support\Backups\BackupReceivers;
use App\Support\Backups\ReceiverKey;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\AppScaling;
use App\Support\Firewall;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Projects\Placement;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Moves a machine's apps onto another machine, as a record that survives
 * restarts and moves on as the machines report jobs finished (and once a
 * minute from moves:tick). This is a move's "apps" mode; one of the whole
 * machine ("machine" mode) is MachineClones', which every public step here
 * hands it:
 *
 *   copying       each app is deployed on the destination from its last
 *                 deploy, without its domains, and its data is sent over (a
 *                 snapshot the source sends to the destination's backup
 *                 receiver, which the destination restores and checks)
 *   ready         every app runs on the destination with its data
 *   switching     the source's apps are stopped (databases keep running to
 *                 be dumped), and so is what uses the databases on the
 *                 destination; the data is copied again, databases first,
 *                 and the apps are deployed on the destination with their
 *                 domains, which starts them there again
 *   switched      the domains are served by the destination once DNS points
 *                 there; deploys on push and deploy hooks follow the apps
 *   rolling_back  the source's apps start again, retried until they have;
 *                 DNS and the tunnel go back to the source, and the
 *                 destination's copies stop
 *   completed, rolled_back, cancelled or failed
 *
 * The source is only ever stopped, never removed. Each step runs in one
 * transaction, and the jobs it queues are sent only once it commits, so a
 * step that fails part way sends nothing and what a step sent is always on
 * record. The key the source sends data with is allowed in on the
 * destination only while the move needs it.
 */
final class MachineMoves
{
    private const int DATA_TIMEOUT = 6 * 3600;

    /** States the tick moves on. */
    private const array WORKING = ['copying', 'switching', 'rolling_back'];

    /** States the source may still send data in: a failed move can be tried again. */
    private const array NEEDS_KEY = ['copying', 'ready', 'switching', 'failed'];

    /** Times a tunnel stop or a removal on the destination is tried before it's left to the user. */
    private const int TRIES = 3;

    /** The longest a failed try at taking the move's key off the destination waits before the next, in minutes. */
    private const int REVOKE_WAIT_MAX = 24 * 60;

    /** How long a sent copy waits for the destination to report the container it's restored into. */
    private const int RESTORE_WAIT_MINUTES = 30;

    /** @var list<DaemonJob> jobs queued by the step running now */
    private array $queued = [];

    /** Settling refused jobs now: a step this starts leaves its own refusals to the tick, so a machine that refuses everything can't loop. */
    private bool $settling = false;

    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly MachineMoveCheck $check,
        private readonly ReceiverKey $keys,
        private readonly CloudflareDns $dns,
        private readonly MachineClones $clones,
    ) {}

    /**
     * Whether this panel starts moves (SERVEROS_MOVES): on, off, or "staff" for its admins only,
     * to try them on real machines before anyone else sees them. One under way carries on either way.
     */
    public static function enabled(?User $user = null): bool
    {
        $setting = config('serveros.moves');
        if ($setting === 'staff') {
            return $user?->is_admin === true;
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL);
    }

    public static function active(Machine $from): ?MachineMove
    {
        return MachineMove::query()->where('from_machine_id', $from->id)
            ->whereIn('state', MachineMove::ACTIVE)->latest('id')->first();
    }

    /**
     * Why a move from one machine to the other can't start now: one is
     * already moving, or receiving a move. A machine receives one move at a
     * time, so two moves can't deploy the same app name or port onto it.
     */
    public static function busy(Machine $from, Machine $to): ?string
    {
        $moves = MachineMove::query()->whereIn('state', MachineMove::ACTIVE)
            ->where(fn ($q) => $q->whereIn('from_machine_id', [$from->id, $to->id])->orWhereIn('to_machine_id', [$from->id, $to->id]))
            ->with(['from:id,name', 'to:id,name'])->orderBy('id')->get();
        if ($moves->contains(fn (MachineMove $m) => $m->from_machine_id === $from->id)) {
            return self::say('A move from :from is already under way.', ['from' => $from->name]);
        }
        $move = $moves->first();

        $receiver = $move !== null && $move->to_machine_id === $from->id ? $from->name : $to->name;

        return match (true) {
            $move === null => null,
            $move->from_machine_id === $to->id => $move->whole()
                ? self::say(':to is moving to :other. Finish that move first.', ['to' => $to->name, 'other' => $move->to->name])
                : self::say(':to is moving its apps to :other. Finish that move first.', ['to' => $to->name, 'other' => $move->to->name]),
            $move->whole() => self::say(':from is taking everything on :other. Finish that move first.', ['from' => $receiver, 'other' => $move->from->name]),
            default => self::say(':from is receiving apps from :other. Finish that move first.', ['from' => $receiver, 'other' => $move->from->name]),
        };
    }

    /**
     * Why the app can't be deployed on the machine now: a move is copying it
     * from there (a new version would leave the move copying from containers
     * that are gone), switching it over with its writers stopped for the
     * final copy, or it runs on the destination now.
     */
    public static function deployRefusal(Machine $machine, ?string $app): ?string
    {
        if ($app === null) {
            return null;
        }
        if (($reason = self::wholeMoveRefusal($machine)) !== null) {
            return $reason;
        }
        $move = MachineMove::query()->where('mode', 'apps')->where('from_machine_id', $machine->id)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('round', 1)->whereIn('state', ['copying', 'ready', 'failed']))
                ->orWhere(fn ($q) => $q->where('round', 2)->whereIn('state', ['switching', 'switched', 'failed'])))
            ->whereHas('apps', fn ($q) => $q->where('name', $app))
            ->with('to:id,name')->first();
        if ($move === null) {
            return null;
        }
        $names = ['app' => $app, 'to' => $move->to->name, 'from' => $machine->name];

        return $move->round === 1
            ? self::say(':app is being copied to :to for a move. Cancel the move before deploying it on :from.', $names)
            : self::say(':app is moving to :to. Finish or roll back the move before deploying it on :from.', $names);
    }

    /**
     * Why the app's copies can't change on the machine now: a move is
     * switching it over between this machine and another, has switched it,
     * or is rolling it back, and the move is what starts and stops it there.
     * The autoscaler holds it, and scale jobs are refused.
     */
    public static function scalingRefusal(Machine $machine, ?string $app): ?string
    {
        if ($app === null) {
            return null;
        }
        if (($reason = self::wholeMoveRefusal($machine)) !== null) {
            return $reason;
        }
        $move = MachineMove::query()->where('mode', 'apps')->where('round', 2)->whereIn('state', ['switching', 'switched', 'rolling_back', 'failed'])
            ->where(fn ($q) => $q->where('from_machine_id', $machine->id)->orWhere('to_machine_id', $machine->id))
            ->whereHas('apps', fn ($q) => $q->where('name', $app))
            ->with(['from:id,name', 'to:id,name'])->first();

        return $move === null ? null : self::say(':app is moving from :from to :to. Its copies can change once the move is finished or rolled back.', [
            'app' => $app, 'from' => $move->from->name, 'to' => $move->to->name,
        ]);
    }

    /**
     * Why nothing deploys to, or scales on, a machine a whole-machine move
     * is under way to or from: everything on the destination is replaced by
     * the copy (and once switched over, it's the old machine, kept to roll
     * back to), and the source has stopped what writes while it switches
     * over or rolls back. Once switched over, the source is the new machine.
     */
    private static function wholeMoveRefusal(Machine $machine): ?string
    {
        $move = MachineMove::query()->where('mode', 'machine')->whereIn('state', MachineMove::ACTIVE)
            ->where(fn ($q) => $q->where('from_machine_id', $machine->id)->orWhere('to_machine_id', $machine->id))
            ->with(['from:id,name', 'to:id,name'])->latest('id')->first();
        if ($move === null) {
            return null;
        }
        $names = ['from' => $move->from->name, 'to' => $move->to->name];
        if ($move->to_machine_id === $machine->id) {
            return self::say(':to is taking everything on :from in a move. Deploy on it once the move is finished, rolled back or cancelled.', $names);
        }

        return $move->round === 2 && in_array($move->state, ['switching', 'rolling_back', 'failed'], true)
            ? self::say(':from is switching over to :to in a move. Try again once it has switched over or rolled back.', $names)
            : null;
    }

    /** Why the machine can't be removed now: a move to or from it is under way, and removing it would lose the move. */
    public static function blocksRemoval(Machine $machine): ?string
    {
        $move = self::underWay($machine);

        return $move === null ? null : self::say('A move from :from to :to is under way. Finish, roll back or cancel it before removing :machine.', [
            'from' => $move->from->name, 'to' => $move->to->name, 'machine' => $machine->name,
        ]);
    }

    /**
     * Why the machine can't go to another workspace now: a move to or from
     * it is under way, and the move and its jobs stay with this workspace.
     */
    public static function blocksWorkspaceMove(Machine $machine): ?string
    {
        $move = self::underWay($machine);

        return $move === null ? null : self::say('A move from :from to :to is under way. Finish, roll back or cancel it before moving :machine to another workspace.', [
            'from' => $move->from->name, 'to' => $move->to->name, 'machine' => $machine->name,
        ]);
    }

    /**
     * The Cloudflare Tunnel a switch-over is moving for the machine, as its
     * source or its destination: its apps' records stay on that tunnel the
     * whole time, whichever machine runs it at the moment. A deploy with
     * domains on the destination goes out before the tunnel has moved there,
     * and the source gives the tunnel up before a rollback brings it back.
     */
    public static function tunnelThrough(Machine $machine): ?string
    {
        $move = MachineMove::query()->whereIn('state', MachineMove::ACTIVE)->where('round', 2)->whereNotNull('tunnel')
            ->where(fn ($q) => $q->where('from_machine_id', $machine->id)->orWhere('to_machine_id', $machine->id))
            ->latest('id')->first();
        $token = $move?->tunnel_token;

        return is_string($token) ? CloudflareTunnel::tunnelId($token) : null;
    }

    /** The move to or from the machine that's under way, if any. */
    private static function underWay(Machine $machine): ?MachineMove
    {
        return MachineMove::query()->whereIn('state', MachineMove::ACTIVE)
            ->where(fn ($q) => $q->where('from_machine_id', $machine->id)->orWhere('to_machine_id', $machine->id))
            ->with(['from:id,name', 'to:id,name'])->first();
    }

    /**
     * Starts a move of the whole machine ("machine") or only its apps
     * ("apps"). Without a mode, it's the whole machine when the check says
     * it can be, and only the apps otherwise.
     *
     * @throws RuntimeException
     */
    public function start(Machine $from, Machine $to, User $user, ?string $mode = null): MachineMove
    {
        if (! self::enabled($user)) {
            throw new RuntimeException(self::say('Moving apps isn’t turned on for this panel.'));
        }
        if (($reason = self::busy($from, $to)) !== null) {
            throw new RuntimeException($reason);
        }
        $check = $this->check->run($from, $to);
        if (($mode ?? $check['mode']) === 'machine') {
            if (! $check['machine']['ready']) {
                throw new RuntimeException($check['machine']['blocking'][0] ?? self::say('This move can’t start yet.'));
            }
            try {
                return $this->clones->start($from, $to, $user)->refresh();
            } catch (UniqueConstraintViolationException) {
                throw new RuntimeException(self::say('A move from :from is already under way.', ['from' => $from->name]));
            }
        }
        if (! $check['ready']) {
            throw new RuntimeException($check['blocking'][0] ?? self::say('This move can’t start yet.'));
        }

        try {
            $move = $this->step(function () use ($from, $to, $user) {
                // Both machines are locked, so two starts at once, or A to B
                // beside B to A, can't both get past this check.
                Machine::query()->whereKey([$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
                if (($reason = self::busy($from, $to)) !== null) {
                    throw new RuntimeException($reason);
                }

                $move = MachineMove::query()->create([
                    'workspace_id' => $from->workspace_id,
                    'from_machine_id' => $from->id,
                    'to_machine_id' => $to->id,
                    'user_id' => $user->id,
                    'state' => 'copying',
                ]);
                if (Firewall::report($to) !== null) {
                    // A port already open there is left as it is, now and when the move is undone.
                    $open = MachineFile::openedPorts($to);
                    $move->forceFill(['firewall' => array_map(fn (string $rule) => [
                        'rule' => $rule, 'state' => in_array($rule, $open, true) || self::allowedOn($to, $rule) ? 'opened' : 'waiting', 'job' => null, 'error' => null,
                    ], MachineFile::openedPorts($from))])->save();
                }
                foreach (MachineFile::apps($from) as $app) {
                    $row = $move->apps()->create(['name' => $app['name'], 'source' => $app['source'], 'state' => 'deploying']);
                    foreach (self::dataOf($from, $app['name']) as $service) {
                        $row->copies()->create($service + ['state' => 'waiting']);
                    }
                }

                if ($move->copies()->exists()) {
                    $this->setUpReceiver($move, $user);
                }
                foreach ($move->apps as $app) {
                    $this->deploy($move, $app, $user, false);
                }
                Activity::record($move->workspace_id, 'machine.move_start', $from->name, $from, $user, ['to' => $to->name, 'apps' => $move->apps->count()]);

                return $move;
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException(self::say('A move from :from is already under way.', ['from' => $from->name]));
        }

        $this->advance($move);

        return $move->refresh();
    }

    /**
     * A tunnel on the source needs its token: the panel keeps none once the
     * tunnel has started, so it's pasted here and kept with the move until
     * the move is over.
     *
     * @throws RuntimeException
     */
    public function switchOver(MachineMove $move, User $user, ?string $tunnelToken = null): void
    {
        if ($move->whole()) {
            $this->clones->switchOver($move, $user);

            return;
        }
        // What's stopped is recorded in the same transaction as the stops,
        // which go out only once it commits: a failure part way sends none.
        $this->step(function () use ($move, $user, $tunnelToken) {
            $locked = self::lock($move);
            if ($locked->state !== 'ready') {
                throw new RuntimeException(self::say('Only a move that’s ready can switch over.'));
            }
            foreach ([$locked->from, $locked->to] as $machine) {
                if (($reason = $this->queue->unavailableReason($machine, 'deploy')) !== null) {
                    throw new RuntimeException(self::say($reason[0], $reason[1]));
                }
            }
            // A deploy still on its way on the source would start an app
            // again after its writers stopped; new ones are refused from here.
            $deploying = DaemonJob::query()->where('machine_id', $locked->from_machine_id)->where('kind', 'deploy')
                ->whereIn('service', $locked->apps->pluck('name'))->whereIn('state', ['queued', 'running'])->get()
                ->first(fn (DaemonJob $job) => ! $job->isStale());
            if ($deploying !== null) {
                throw new RuntimeException(self::say(':app is being deployed on :from. Switch over once that has finished.', ['app' => (string) $deploying->service, 'from' => $locked->from->name]));
            }
            // The final copy is from the containers the first one came from:
            // one a rollback or a deploy has replaced since can't be copied.
            foreach ($locked->apps as $app) {
                foreach ($app->copies as $copy) {
                    if (self::keyOf($locked->from, $copy->container) === null) {
                        throw new RuntimeException(self::say(':container on :from has changed since the move started, so its data can’t be copied from it. Cancel the move and start it again.', ['container' => $copy->container, 'from' => $locked->from->name]));
                    }
                }
            }
            $tunnel = null;
            if (CloudflareTunnel::active($locked->from)) {
                $tunnel = ['state' => 'pending', 'job' => null, 'tries' => 0];
                if (! CloudflareTunnel::supported($locked->to)) {
                    throw new RuntimeException(self::say(':to’s daemon can’t run :from’s Cloudflare Tunnel yet. It updates itself, or run “sudo serverosd update” on it.', ['to' => $locked->to->name, 'from' => $locked->from->name]));
                }
                $id = $tunnelToken === null ? null : CloudflareTunnel::tunnelId($tunnelToken);
                if ($id === null) {
                    throw new RuntimeException(self::say('Paste the token of :from’s Cloudflare Tunnel, so the tunnel moves with the apps.', ['from' => $locked->from->name]));
                }
                $known = $locked->from->tunnel['tunnel_id'] ?? null;
                if (is_string($known) && $known !== $id) {
                    throw new RuntimeException(self::say('That token is for another tunnel, not the one on :from.', ['from' => $locked->from->name]));
                }
            }

            // Writers stop first, so the final copy has everything they wrote;
            // databases keep running, since they're dumped while they run.
            $stopped = [];
            foreach ($locked->apps as $app) {
                foreach (self::containers($locked->from, $app->name) as $service) {
                    if (in_array($service['details']['backup'] ?? null, MachineMoveCopy::DUMPS, true) || ($service['status'] ?? null) !== 'running') {
                        continue;
                    }
                    $job = $this->send($locked->from, $user, 'service_action', ['type' => 'service_action', 'service' => $service['key'], 'action' => 'stop'], $service['key']);
                    $stopped[] = ['key' => (string) $service['key'], 'job' => $job->id, 'start' => null, 'error' => null];
                }
            }

            // The final copy's databases are restored into while the copies
            // deployed at the start still run on the destination, connected
            // to them: the restore can't drop a database in use, and the rows
            // already there clash with the ones it brings. So everything else
            // of the moved apps there stops first. The deploys with domains
            // start them again once the databases are back.
            $quieted = [];
            foreach (self::writersOn($locked->to, $locked) as $key) {
                $job = $this->send($locked->to, $user, 'service_action', ['type' => 'service_action', 'service' => $key, 'action' => 'stop'], $key);
                $quieted[] = ['key' => $key, 'job' => $job->id];
            }

            // As if a person had stopped them: nothing scales them up again
            // there, during the move or once it's finished.
            foreach ($locked->apps as $app) {
                AppScaling::markStopped($locked->from, $app->name, true);
            }

            MachineMoveCopy::query()->whereIn('machine_move_app_id', MachineMoveApp::query()->where('machine_move_id', $locked->id)->select('id'))
                ->update(['state' => 'waiting', 'round' => 2, 'backup_job_id' => null, 'restore_job_id' => null, 'snapshot' => null, 'received' => null, 'error' => null]);
            $locked->forceFill([
                'state' => 'switching',
                'round' => 2,
                'stopped' => $stopped,
                'destination_stopped' => $quieted,
                'tunnel' => $tunnel,
                'tunnel_token' => $tunnel === null ? null : $tunnelToken,
                'handover' => $this->holdPushes($locked),
                'error' => null,
            ])->save();
            Activity::record($locked->workspace_id, 'machine.move_switch', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name]);
        });

        $this->advance($move);
    }

    /**
     * Starts the source's apps again, and keeps trying until each has: a
     * source that's offline now gets them started once it's back. DNS and
     * the tunnel go back to the source, the destination's copies lose their
     * domains and stop (they're kept, with anything written to them since
     * the switch-over), and the ports the move opened there close.
     *
     * @throws RuntimeException
     */
    public function rollBack(MachineMove $move, User $user): void
    {
        if ($move->whole()) {
            $this->clones->rollBack($move, $user);

            return;
        }
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if (! in_array($locked->state, ['switching', 'switched', 'failed'], true) || $locked->round !== 2) {
                throw new RuntimeException(self::say('This move can’t be rolled back.'));
            }
            $locked->forceFill([
                'state' => 'rolling_back',
                'error' => null,
                'stopped' => array_map(fn (array $s) => ['key' => $s['key'], 'job' => $s['job'], 'start' => null, 'error' => null], $locked->stopped ?? []),
                // The destination's copies stop again at the end of the rollback.
                'destination_stopped' => null,
                'firewall' => self::unopened($locked->firewall),
            ])->save();
            $this->giveBackPushes($locked);
            Activity::record($locked->workspace_id, 'machine.move_rollback', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name]);
        });

        $this->advance($move);
    }

    /** @throws RuntimeException */
    public function finish(MachineMove $move, User $user): void
    {
        if ($move->whole()) {
            $this->clones->finish($move, $user);

            return;
        }
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if ($locked->state !== 'switched') {
                throw new RuntimeException(self::say('Only a move that has switched over can be finished.'));
            }
            $locked->forceFill(['state' => 'completed', 'finished_at' => now()])->save();
            $this->revoke($locked, $user);
            Activity::record($locked->workspace_id, 'machine.move_finish', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name]);
        });
    }

    /**
     * Stops a move before the switch-over, and removes what it deployed on
     * the destination (with the data copied there) and closes the ports it
     * opened there, so trying again starts clean. Nothing on the source
     * changes.
     *
     * @throws RuntimeException
     */
    public function cancel(MachineMove $move, User $user): void
    {
        if ($move->whole()) {
            $this->clones->cancel($move, $user);

            return;
        }
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if (! in_array($locked->state, ['copying', 'ready', 'failed'], true) || $locked->round !== 1) {
                throw new RuntimeException(self::say('A move that has started switching over is rolled back instead.'));
            }
            $locked->forceFill(['state' => 'cancelled', 'finished_at' => now(), 'firewall' => self::unopened($locked->firewall)])->save();
            foreach ($locked->apps as $app) {
                if ($app->deploy_job_id !== null) {
                    $app->forceFill(['state' => 'removing', 'error' => null])->save();
                }
            }
            $this->revoke($locked, $user);
            Activity::record($locked->workspace_id, 'machine.move_cancel', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name]);
        });

        $this->cleanUp($move);
    }

    /** @throws RuntimeException */
    public function retry(MachineMove $move, User $user): void
    {
        if ($move->whole()) {
            $this->clones->retry($move, $user);

            return;
        }
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if ($locked->state !== 'failed') {
                throw new RuntimeException(self::say('Only a move that failed can be tried again.'));
            }
            $locked->forceFill(['state' => $locked->round === 1 ? 'copying' : 'switching', 'error' => null])->save();

            if ($locked->receiver_state === 'failed') {
                $this->setUpReceiver($locked, $user);
            }
            if ($locked->round === 2) {
                $this->stopAgain($locked, $user);
                $this->quietAgain($locked, $user);
                // A tunnel step that failed is sent again on the next pass.
                $tunnel = $locked->tunnel;
                $job = ($tunnel['job'] ?? null) === null ? null : DaemonJob::query()->find($tunnel['job']);
                if ($tunnel !== null && in_array($tunnel['state'], ['starting', 'stopping_source'], true)
                    && $job?->state !== 'succeeded' && ! ($job !== null && $job->isActive() && ! $job->isStale())) {
                    $locked->forceFill(['tunnel' => ['state' => $tunnel['state'], 'job' => null, 'tries' => 0]])->save();
                }
            }
            foreach ($locked->apps as $app) {
                foreach ($app->copies as $copy) {
                    if ($copy->state === 'failed') {
                        $copy->forceFill(['state' => $copy->received !== null ? 'sent' : 'waiting', 'error' => null])->save();
                    }
                }
                if ($app->state !== 'failed') {
                    continue;
                }
                $deployed = $app->deploy_job_id !== null && DaemonJob::query()->whereKey($app->deploy_job_id)->value('state') === 'succeeded';
                if ($deployed) {
                    $app->forceFill(['state' => $locked->round === 1 ? 'deployed' : 'ready', 'error' => null])->save();
                } else {
                    $this->deploy($locked, $app, $user, $locked->round === 2 && $app->copies->every(fn (MachineMoveCopy $c) => $c->state === 'copied'));
                }
            }
            Activity::record($locked->workspace_id, 'machine.move_retry', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name]);
        });

        $this->advance($move);
    }

    public function jobFinished(DaemonJob $job): void
    {
        if ($job->isActive()) {
            return;
        }
        if (in_array($job->kind, MachineClones::KINDS, true)) {
            $this->clones->jobFinished($job);

            return;
        }
        $ok = $job->state === 'succeeded';
        $error = mb_substr((string) ($job->error['message'] ?? self::say('The job didn’t finish.')), 0, 1000);
        $moves = [];
        $cleanUps = [];

        // A job's result is applied only while its row is still waiting on
        // it: the gateway and the tick can both report the same job, and a
        // second report must not undo a step the first one led to.
        foreach (MachineMove::query()->where('receiver_job_id', $job->id)->where('receiver_state', 'setting_up')->get() as $move) {
            $values = $ok
                ? ['receiver_state' => 'ready', 'host_key' => is_string($job->result['host_key'] ?? null) ? mb_substr($job->result['host_key'], 0, 1000) : null]
                : ['receiver_state' => 'failed', 'error' => self::say(':to couldn’t be set up to receive data: :error', ['to' => $move->to->name, 'error' => $error])];
            if (MachineMove::query()->whereKey($move->id)->where('receiver_job_id', $job->id)->where('receiver_state', 'setting_up')->update($values) > 0) {
                $moves[$move->id] = $move;
            }
        }
        // The key is gone only once the destination says so; otherwise the tick takes it off again.
        if ($ok) {
            foreach (MachineMove::query()->where('receiver_job_id', $job->id)->where('receiver_state', 'revoking')->get() as $move) {
                $move->forceFill(['receiver_state' => 'revoked', 'error' => $move->error === self::keyLeft($move) ? null : $move->error])->save();
            }
        }
        foreach (MachineMoveApp::query()->where('deploy_job_id', $job->id)->get() as $app) {
            if (in_array($app->state, ['deploying', 'deploying_domains'], true)) {
                MachineMoveApp::query()->whereKey($app->id)->where('deploy_job_id', $job->id)->where('state', $app->state)->update($ok
                    ? ['state' => $app->state === 'deploying' ? 'deployed' : 'switched', 'error' => null]
                    : ['state' => 'failed', 'error' => $error]);
            } elseif ($app->state === 'removing_domains') {
                $this->domainsRemoved($app, $ok ? null : $error);
            } elseif ($app->state === 'removing') {
                $cleanUps[$app->machine_move_id] = $app->move;
            }
            $moves[$app->machine_move_id] = $app->move;
        }
        foreach (MachineMoveCopy::query()->where('backup_job_id', $job->id)->where('state', 'sending')->get() as $copy) {
            $received = $ok ? self::receivedPath($job) : null;
            $values = $ok && $received !== null
                ? ['state' => 'sent', 'snapshot' => mb_substr((string) $job->result['snapshot'], 0, 80), 'received' => $received, 'bytes' => is_numeric($job->result['bytes'] ?? null) ? (int) $job->result['bytes'] : null]
                : ['state' => 'failed', 'error' => $ok ? self::say('The machine didn’t say where it sent the data.') : $error];
            if (MachineMoveCopy::query()->whereKey($copy->id)->where('backup_job_id', $job->id)->where('state', 'sending')->update($values) > 0) {
                $moves[$copy->app->machine_move_id] = $copy->app->move;
            }
        }
        foreach (MachineMoveCopy::query()->where('restore_job_id', $job->id)->where('state', 'restoring')->get() as $copy) {
            $values = $ok ? ['state' => 'copied', 'error' => null] : ['state' => 'failed', 'error' => $error];
            if (MachineMoveCopy::query()->whereKey($copy->id)->where('restore_job_id', $job->id)->where('state', 'restoring')->update($values) > 0) {
                $moves[$copy->app->machine_move_id] = $copy->app->move;
            }
        }
        if ($job->kind === 'firewall_rule') {
            $closing = MachineMove::query()->where('mode', 'apps')->where('state', 'cancelled')->where('to_machine_id', $job->machine_id)
                ->whereNotNull('firewall')->where('finished_at', '>=', now()->subDay())->get();
            foreach ($closing as $move) {
                $cleanUps[$move->id] = $move;
            }
        }
        if ($job->kind === 'service_remove') {
            $removing = MachineMove::query()->where('mode', 'apps')->where('state', 'cancelled')->where('to_machine_id', $job->machine_id)
                ->whereHas('apps', fn ($q) => $q->where('state', 'removing'))->get();
            foreach ($removing as $move) {
                $cleanUps[$move->id] = $move;
            }
        }
        if (in_array($job->kind, ['service_action', 'firewall_rule', CloudflareTunnel::KIND], true)) {
            // The source's apps stopping or starting, ports opening, or the tunnel moving.
            $waiting = MachineMove::query()->where('mode', 'apps')->whereIn('state', self::WORKING)
                ->where(fn ($q) => $q->where('from_machine_id', $job->machine_id)->orWhere('to_machine_id', $job->machine_id))->get();
            foreach ($waiting as $move) {
                $moves[$move->id] = $move;
            }
        }

        foreach ($moves as $move) {
            $this->advance($move);
        }
        foreach ($cleanUps as $move) {
            $this->cleanUp($move);
        }
    }

    /**
     * A machine's daemon said hello. A whole-machine move waiting for its
     * destination to come back from its restart moves on: the destination
     * takes the source's row, which is returned as the row the daemon is.
     */
    public function saidHello(Machine $machine): Machine
    {
        return $this->clones->saidHello($machine);
    }

    public function tick(CarbonImmutable $now): void
    {
        $this->clones->tick($now);

        foreach (MachineMove::query()->where('mode', 'apps')->whereIn('state', self::WORKING)->get() as $move) {
            foreach ($this->inFlight($move) as [$id, $timeout]) {
                $job = DaemonJob::query()->find($id);
                if ($job === null) {
                    $this->jobGone($id, self::say('The job is gone. Try the move again.'));
                } elseif (! $job->isActive()) {
                    $this->jobFinished($job);
                } elseif ($job->created_at?->lt($now->subSeconds($timeout + 15 * 60))) {
                    $this->jobGone($id, self::say(':machine didn’t report the job finishing.', ['machine' => $job->machine->name]));
                }
            }
            $this->advance($move);
        }

        // What a cancelled move deployed, removed once the destination can,
        // and the ports it opened there, closed.
        $cancelled = MachineMove::query()->where('mode', 'apps')->where('state', 'cancelled')
            ->where(fn ($q) => $q->whereHas('apps', fn ($q) => $q->where('state', 'removing'))
                ->orWhere(fn ($q) => $q->whereNotNull('firewall')->where('finished_at', '>=', $now->subDay())))->get();
        foreach ($cancelled as $move) {
            $this->cleanUp($move);
        }

        // Keys a move no longer needs that are still allowed in: the
        // destination was offline, or its removal failed or never finished.
        $revoking = MachineMove::query()->where('mode', 'apps')->whereNotIn('state', self::NEEDS_KEY)
            ->whereIn('receiver_state', ['setting_up', 'ready', 'failed', 'revoking'])->get();
        foreach ($revoking as $move) {
            $owner = $move->user ?? $move->workspace->owner;
            if ($owner !== null) {
                $this->step(fn () => $this->revoke(self::lock($move), $owner));
            }
        }
    }

    /** @return array<string, mixed> */
    public static function present(MachineMove $move): array
    {
        $move->loadMissing(['from', 'to', 'apps.copies']);
        $domains = [];
        foreach ($move->apps as $app) {
            $spec = Deploys::lastDeploy($move->from, $app->name)?->command['job'] ?? [];
            $domains = [...$domains, ...array_map('strval', (array) ($spec['domains'] ?? []))];
        }

        $whole = $move->whole() ? MachineClones::present($move) : null;
        if ($whole !== null && is_array($whole['domains'])) {
            $domains = [...$whole['domains']['cloudflare'], ...$whole['domains']['manual']];
        }

        return [
            'id' => $move->id,
            'mode' => $move->mode,
            'state' => $move->state,
            'round' => $move->round,
            'error' => $move->error,
            'from' => ['id' => $move->from->id, 'name' => $move->from->name, 'address' => $move->from->ip_address],
            'to' => ['id' => $move->to->id, 'name' => $move->to->name, 'address' => $move->to->ip_address],
            'domains' => array_values(array_unique($domains)),
            'stopped' => count($move->stopped ?? []),
            'firewall' => array_map(fn (array $e) => ['rule' => $e['rule'], 'state' => $e['state'], 'error' => $e['error']], $move->firewall ?? []),
            'tunnel' => $move->tunnel['state'] ?? null,
            // The switch-over moves the source's tunnel, with a token pasted for it.
            'asksTunnelToken' => $whole === null && $move->state === 'ready' && CloudflareTunnel::active($move->from),
            // A whole machine's copy, switch-over and swap.
            'clone' => $whole,
            'startedAt' => $move->created_at?->toIso8601String(),
            'switchedAt' => $move->switched_at?->toIso8601String(),
            'finishedAt' => $move->finished_at?->toIso8601String(),
            'apps' => $move->apps->map(fn (MachineMoveApp $app) => [
                'name' => $app->name,
                'state' => $app->state,
                'error' => $app->error,
                'copies' => $app->copies->map(fn (MachineMoveCopy $copy) => [
                    'container' => $copy->container,
                    'method' => $copy->method,
                    'state' => $copy->state,
                    'bytes' => $copy->bytes,
                    'error' => $copy->error,
                ])->values()->all(),
            ])->values()->all(),
            'can' => [
                'switch' => $move->state === 'ready',
                'rollBack' => in_array($move->state, ['switching', 'switched', 'failed'], true) && $move->round === 2,
                'finish' => $move->state === 'switched',
                'cancel' => in_array($move->state, ['copying', 'ready', 'failed'], true) && $move->round === 1,
                'retry' => $move->state === 'failed',
            ],
        ];
    }

    /**
     * Runs one step of a move in a transaction, with the jobs it queues sent
     * to their machines only once it commits. A job the gateway refuses then
     * is finished at once, so the move notices without waiting for the tick.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function step(callable $work): mixed
    {
        $outer = $this->queued;
        $this->queued = [];
        try {
            $result = DB::transaction(fn () => DaemonJobQueue::afterCommit($work));
            /** @var list<DaemonJob> $queued filled by send() while `$work` ran */
            $queued = $this->queued;
        } finally {
            $this->queued = $outer;
        }
        if (! $this->settling) {
            $this->settling = true;
            try {
                foreach ($queued as $job) {
                    if ($job->refresh()->state === 'refused') {
                        $this->jobFinished($job);
                    }
                }
            } finally {
                $this->settling = false;
            }
        }

        return $result;
    }

    private static function lock(MachineMove $move): MachineMove
    {
        return MachineMove::query()->lockForUpdate()->findOrFail($move->id);
    }

    /**
     * @param  array<string, mixed>  $job
     *
     * @throws RuntimeException
     */
    private function send(Machine $machine, User $user, string $kind, array $job, ?string $service, int $timeout = 300): DaemonJob
    {
        $record = $this->queue->queue($machine, $user, $kind, $job, $service, $timeout);
        $this->queued[] = $record;

        return $record;
    }

    private function advance(MachineMove $move): void
    {
        $this->step(function () use ($move) {
            $move = MachineMove::query()->lockForUpdate()->find($move->id);
            if ($move === null || $move->whole() || ! in_array($move->state, self::WORKING, true)) {
                return;
            }
            $user = $move->user ?? $move->workspace->owner;
            if ($user === null) {
                return;
            }
            if ($move->state === 'rolling_back') {
                $this->advanceRollback($move, $user);

                return;
            }
            if ($move->receiver_state === 'failed') {
                $move->forceFill(['state' => 'failed'])->save();

                return;
            }
            if ($move->round === 2 && ($stops = $this->stops($move->stopped)) !== 'done') {
                if ($stops === 'failed') {
                    $move->forceFill(['state' => 'failed', 'error' => self::say('Some of :from’s apps couldn’t be stopped for the final copy. Try again, or roll back to start them again.', ['from' => $move->from->name])])->save();
                }

                return;
            }
            if ($move->round === 2 && ($stops = $this->stops($move->destination_stopped)) !== 'done') {
                if ($stops === 'failed') {
                    $move->forceFill(['state' => 'failed', 'error' => self::say('Some of the apps on :to couldn’t be stopped before the final copy restores their databases. Try again, or roll back.', ['to' => $move->to->name])])->save();
                }

                return;
            }

            if ($move->round === 1) {
                $this->advanceFirewall($move, $user);
            }
            foreach ($move->apps as $app) {
                $this->advanceApp($move, $app, $user);
            }
            $this->settle($move, $user);
        });
    }

    /** Opens the source's ports on the destination one at a time; a port that won't open is reported, not fatal. */
    private function advanceFirewall(MachineMove $move, User $user): void
    {
        $entries = $move->firewall ?? [];
        foreach ($entries as $i => $entry) {
            if ($entry['state'] === 'opening') {
                $job = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
                if ($job !== null && $job->isActive() && ! $job->isStale()) {
                    return;
                }
                $entries[$i] = $job?->state === 'succeeded'
                    ? ['state' => 'opened', 'error' => null] + $entry
                    : ['state' => 'failed', 'error' => mb_substr((string) ($job?->error['message'] ?? self::say('The port couldn’t be opened.')), 0, 500)] + $entry;
            }
        }
        foreach ($entries as $i => $entry) {
            if ($entry['state'] === 'waiting') {
                try {
                    [$port, $proto] = explode('/', $entry['rule']);
                    $job = $this->send($move->to, $user, 'firewall_rule', MachineFirewallController::job('open', (int) $port, $proto), null, 120);
                    $entries[$i] = ['state' => 'opening', 'job' => $job->id] + $entry;
                    Activity::record($move->workspace_id, 'machine.firewall', $move->to->name, $move->to, $user, ['action' => 'open', 'port' => $entry['rule']]);
                } catch (RuntimeException $e) {
                    $entries[$i] = ['state' => 'failed', 'error' => $e->getMessage()] + $entry;
                }
                break;
            }
        }
        $move->forceFill(['firewall' => $entries])->save();
    }

    /**
     * Moves the source's Cloudflare Tunnel once the apps have their domains:
     * started on the destination with the same token first, so traffic always
     * has somewhere to go, then stopped on the source. True once it's moved.
     */
    private function advanceTunnel(MachineMove $move, User $user): bool
    {
        $tunnel = $move->tunnel;
        if ($tunnel === null || $tunnel['state'] === 'moved') {
            return true;
        }
        $job = $tunnel['job'] === null ? null : DaemonJob::query()->find($tunnel['job']);
        if ($job !== null && $job->isActive() && ! $job->isStale()) {
            return false;
        }
        if ($tunnel['job'] !== null && $job?->state !== 'succeeded') {
            $move->forceFill(['state' => 'failed', 'error' => self::say('The Cloudflare Tunnel couldn’t be moved: :error', ['error' => (string) ($job?->error['message'] ?? self::say('the job didn’t finish'))])])->save();

            return false;
        }

        // A step with no job yet (the first, or one a retry sends again) is
        // sent; a step that succeeded moves on to the next.
        $next = match (true) {
            $tunnel['state'] === 'pending' => 'starting',
            $tunnel['job'] === null => $tunnel['state'],
            $tunnel['state'] === 'starting' => 'stopping_source',
            default => 'moved',
        };
        try {
            $id = match ($next) {
                'starting' => $this->send($move->to, $user, CloudflareTunnel::KIND, ['type' => 'tunnel', 'action' => 'up', 'token' => (string) $move->tunnel_token], null, 600)->id,
                'stopping_source' => $this->send($move->from, $user, CloudflareTunnel::KIND, ['type' => 'tunnel', 'action' => 'down'], null, 600)->id,
                default => null,
            };
            $move->forceFill(['tunnel' => ['state' => $next, 'job' => $id, 'tries' => 0]])->save();
        } catch (RuntimeException $e) {
            $move->forceFill(['state' => 'failed', 'error' => $e->getMessage()])->save();

            return false;
        }

        return $next === 'moved';
    }

    private function advanceApp(MachineMove $move, MachineMoveApp $app, User $user): void
    {
        $copying = $move->round === 1 ? $app->state === 'deployed' : $app->state === 'ready';
        if (! $copying) {
            return;
        }
        foreach ($app->copies as $copy) {
            $this->advanceCopy($move, $copy, $user);
        }
        if ($app->copies->every(fn (MachineMoveCopy $c) => $c->state === 'copied')) {
            if ($move->round === 1) {
                $app->forceFill(['state' => 'ready'])->save();
            } elseif (self::databasesBack($move)) {
                // A deploy starts the app, which mustn't reach a database still being restored.
                $this->deploy($move, $app, $user, true);
            }
        }
    }

    /** Whether the final copy has restored every database the move copies. */
    private static function databasesBack(MachineMove $move): bool
    {
        return $move->apps->flatMap->copies->every(fn (MachineMoveCopy $c) => ! in_array($c->method, MachineMoveCopy::DUMPS, true) || $c->state === 'copied');
    }

    private function advanceCopy(MachineMove $move, MachineMoveCopy $copy, User $user): void
    {
        if ($copy->state === 'waiting' && $move->receiver_state === 'ready') {
            try {
                $job = $this->send($move->from, $user, 'backup_to', [
                    'type' => 'backup_to',
                    'service' => self::keyOf($move->from, $copy->container) ?? $copy->service,
                    'reason' => 'move',
                    'prefix' => 'moves/'.$move->id,
                    'destination' => self::destination($move),
                ], $copy->service, self::DATA_TIMEOUT);
                $copy->forceFill(['state' => 'sending', 'backup_job_id' => $job->id, 'error' => null])->save();
            } catch (RuntimeException $e) {
                $copy->forceFill(['state' => 'failed', 'error' => $e->getMessage()])->save();
            }
        }

        // Files are restored with their container stopped, which the machine
        // starts again after: in the final copy, only once the databases are back.
        if ($copy->state === 'sent' && $move->round === 2 && ! in_array($copy->method, MachineMoveCopy::DUMPS, true) && ! self::databasesBack($move)) {
            return;
        }
        if ($copy->state === 'sent') {
            $key = self::keyOf($move->to, $copy->container);
            if ($key === null) {
                // The destination hasn't reported its copy of the container
                // yet. One that never shows up fails the copy, so it can be
                // tried again or the move rolled back, instead of waiting.
                if ($copy->updated_at !== null && $copy->updated_at->lt(now()->subMinutes(self::RESTORE_WAIT_MINUTES))) {
                    $copy->forceFill(['state' => 'failed', 'error' => self::say(':container never showed up on :to, so its data couldn’t be restored there.', ['container' => $copy->container, 'to' => $move->to->name])])->save();

                    return;
                }
                $this->queue->rescan($move->to, $user);

                return;
            }
            try {
                $job = $this->send($move->to, $user, 'restore', [
                    'type' => 'restore',
                    'service' => $key,
                    'snapshot' => $copy->snapshot,
                    'received' => $copy->received,
                ], $key, self::DATA_TIMEOUT);
                $copy->forceFill(['state' => 'restoring', 'restore_job_id' => $job->id])->save();
            } catch (RuntimeException $e) {
                $copy->forceFill(['state' => 'failed', 'error' => $e->getMessage()])->save();
            }
        }
    }

    private function settle(MachineMove $move, User $user): void
    {
        $move->load('apps.copies');
        $failed = $move->apps->first(fn (MachineMoveApp $a) => $a->state === 'failed')
            ?? $move->apps->flatMap->copies->first(fn (MachineMoveCopy $c) => $c->state === 'failed');
        if ($failed !== null) {
            $name = $failed instanceof MachineMoveApp ? $failed->name : $failed->container;
            $move->forceFill(['state' => 'failed', 'error' => self::say(':name: :error', ['name' => $name, 'error' => (string) $failed->error])])->save();

            return;
        }

        $opening = collect($move->firewall ?? [])->contains(fn (array $e) => in_array($e['state'], ['waiting', 'opening'], true));
        if ($move->round === 1 && ! $opening && $move->apps->every(fn (MachineMoveApp $a) => $a->state === 'ready')) {
            // Ready once the destination says every app's containers are running.
            foreach ($move->apps as $app) {
                $running = self::containers($move->to, $app->name);
                if ($running === [] || collect($running)->contains(fn (array $s) => ($s['status'] ?? null) !== 'running')) {
                    $this->queue->rescan($move->to, $user);

                    return;
                }
            }
            $move->forceFill(['state' => 'ready'])->save();
        }

        if ($move->round === 2 && $move->apps->every(fn (MachineMoveApp $a) => $a->state === 'switched')) {
            if (! $this->advanceTunnel($move, $user)) {
                return;
            }
            $move->forceFill(['state' => 'switched', 'switched_at' => now(), 'handover' => $this->handOver($move)])->save();
            $this->revoke($move, $user);
        }
    }

    /**
     * One pass of a rollback. Done once every container the switch stopped
     * has started, the tunnel is back on the source, and no app on the
     * destination is still between deploys. A source that can't be reached
     * is tried again on every pass; a start the source tried and failed is
     * reported, not tried forever.
     */
    private function advanceRollback(MachineMove $move, User $user): void
    {
        $done = true;
        $problems = [];
        $offline = $this->queue->unavailable($move->from);

        $stopped = $move->stopped ?? [];
        foreach ($stopped as $i => $entry) {
            $job = ($entry['start'] ?? null) === null ? null : DaemonJob::query()->find($entry['start']);
            if ($job?->state === 'succeeded' || ($entry['error'] ?? null) !== null) {
                continue;
            }
            if ($job !== null && $job->isActive() && ! $job->isStale()) {
                $done = false;

                continue;
            }
            if ($job?->state === 'failed') {
                $stopped[$i]['error'] = mb_substr((string) ($job->error['message'] ?? self::say('It didn’t start.')), 0, 500);

                continue;
            }
            $done = false;
            // A stop still on its way could finish after a start sent now, as
            // the machine runs jobs side by side, and leave it stopped.
            $stop = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
            if ($offline !== null || ($stop !== null && $stop->isActive() && ! $stop->isStale())) {
                continue;
            }
            try {
                $stopped[$i]['start'] = $this->send($move->from, $user, 'service_action', ['type' => 'service_action', 'service' => $entry['key'], 'action' => 'start'], $entry['key'])->id;
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();
            }
        }
        $move->forceFill(['stopped' => $stopped])->save();

        if (! $this->tunnelBack($move, $user, $offline)) {
            $done = false;
        }

        foreach ($move->apps as $app) {
            if (in_array($app->state, ['deploying_domains', 'removing_domains'], true)) {
                // A deploy still on its way finishes first, so it can't take the domains back after.
                $done = false;
            } elseif ($app->state === 'switched' || ($app->state === 'failed' && $app->deploy_job_id !== null)) {
                $this->removeDomains($move, $app, $user);
                $done = $done && $app->state !== 'removing_domains';
            }
        }
        // Then the copies on the destination stop, and the ports the move opened there close.
        $settled = ! $move->apps->contains(fn (MachineMoveApp $a) => in_array($a->state, ['deploying_domains', 'removing_domains'], true));
        if (! $settled || ! $this->stopCopies($move, $user, $problems)) {
            $done = false;
        }
        if (! $this->closePorts($move, $user, $problems)) {
            $done = false;
        }

        if ($offline !== null && ! $done) {
            $problems[] = self::say(':from is offline. Its apps are started once it’s back.', ['from' => $move->from->name]);
        }
        $failed = array_values(array_filter(array_map(fn (array $s) => ($s['error'] ?? null) === null ? null : $s['key'].': '.$s['error'], $stopped)));
        if ($failed !== []) {
            $problems[] = self::say('These didn’t start on :from, so start them from their pages: :list', ['from' => $move->from->name, 'list' => implode('; ', $failed)]);
        }
        if (is_string($move->tunnel['error'] ?? null)) {
            $problems[] = $move->tunnel['error'];
        }
        $problems = [...$problems, ...$move->apps->pluck('error')->filter()->all()];
        $error = $problems === [] ? null : mb_substr(implode(' ', array_unique($problems)), 0, 2000);

        $move->forceFill($done
            ? ['state' => 'rolled_back', 'finished_at' => now(), 'error' => $error]
            : ['error' => $error])->save();
        if ($done) {
            // Running on the source again, as when a person starts them, and
            // stopped on the destination, as when a person stops them.
            foreach ($move->apps as $app) {
                AppScaling::markStopped($move->from, $app->name, false);
                AppScaling::markStopped($move->to, $app->name, true);
            }
            $this->revoke($move, $user);
        }
    }

    /**
     * Puts the tunnel back on the source: started there first (returning),
     * then stopped on the destination (leaving), which is waited for, so
     * the destination doesn't keep answering for the domains. A stop that
     * fails is tried again; one that can't go through is reported.
     * True once it's back.
     */
    private function tunnelBack(MachineMove $move, User $user, ?string $offline): bool
    {
        $tunnel = $move->tunnel;
        $state = $tunnel['state'] ?? null;
        if ($tunnel === null || ! in_array($state, ['starting', 'stopping_source', 'moved', 'returning', 'leaving'], true)) {
            return true;
        }
        $job = $tunnel['job'] === null ? null : DaemonJob::query()->find($tunnel['job']);
        if ($job !== null && $job->isActive() && ! $job->isStale()) {
            return false;
        }

        if ($state === 'leaving') {
            if ($job?->state === 'succeeded') {
                $move->forceFill(['tunnel' => ['state' => 'returned', 'job' => null]])->save();

                return true;
            }
            $tries = $tunnel['tries'] ?? 0;
            if ($tries >= self::TRIES || $this->queue->unavailable($move->to) !== null) {
                $move->forceFill(['tunnel' => ['state' => 'returned', 'job' => null, 'error' => self::say('The Cloudflare Tunnel couldn’t be stopped on :to, so it may still answer for the domains there. Stop it from :to’s page.', ['to' => $move->to->name])]])->save();

                return true;
            }

            return $this->leave($move, $user, $tries);
        }
        if ($state === 'returning' && $job?->state === 'succeeded') {
            return $this->leave($move, $user, 0);
        }
        if ($state === 'returning' && $job?->state === 'failed') {
            $move->forceFill(['tunnel' => ['state' => 'returned', 'job' => null, 'error' => self::say('The Cloudflare Tunnel didn’t start on :from: :error', ['from' => $move->from->name, 'error' => (string) ($job->error['message'] ?? '')])]])->save();

            return true;
        }

        // Not started on the source yet, or the start never got there.
        if ($move->tunnel_token === null) {
            $move->forceFill(['tunnel' => ['state' => 'returned', 'job' => null]])->save();

            return true;
        }
        if ($offline !== null) {
            return false;
        }
        try {
            $id = $this->send($move->from, $user, CloudflareTunnel::KIND, ['type' => 'tunnel', 'action' => 'up', 'token' => $move->tunnel_token], null, 600)->id;
            $move->forceFill(['tunnel' => ['state' => 'returning', 'job' => $id]])->save();
        } catch (RuntimeException) {
            // Tried again on the next pass.
        }

        return false;
    }

    /** Stops the tunnel on the destination, once it's back on the source. */
    private function leave(MachineMove $move, User $user, int $tries): bool
    {
        try {
            $id = $this->send($move->to, $user, CloudflareTunnel::KIND, ['type' => 'tunnel', 'action' => 'down'], null, 600)->id;
        } catch (RuntimeException) {
            $id = null;
        }
        $move->forceFill(['tunnel' => ['state' => 'leaving', 'job' => $id, 'tries' => $tries + 1]])->save();

        return false;
    }

    /**
     * Deploys the app on the destination again without its domains. Its DNS
     * records go back to the source once that's finished, before the
     * destination's own record keeping would let go of them.
     */
    private function removeDomains(MachineMove $move, MachineMoveApp $app, User $user): void
    {
        $spec = Deploys::lastDeploy($move->to, $app->name)?->command['job'] ?? Deploys::lastDeploy($move->from, $app->name)?->command['job'] ?? null;
        if (! is_array($spec) || $this->queue->unavailable($move->to) !== null) {
            $this->domainsRemoved($app, is_array($spec)
                ? self::say('Its domains are still on :to, which is offline. Remove them there.', ['to' => $move->to->name])
                : null);

            return;
        }
        $spec['domains'] = [];
        unset($spec['snapshot_before'], $spec['snapshot_also']);

        try {
            $job = $this->queue->deploy($move->to, $user, $spec);
            $this->queued[] = $job;
            $app->forceFill(['state' => 'removing_domains', 'deploy_job_id' => $job->id, 'error' => null])->save();
        } catch (RuntimeException $e) {
            $this->domainsRemoved($app, $e->getMessage());
        }
    }

    /** The app is back to serving its domains from the source, with its Cloudflare records pointed there. */
    private function domainsRemoved(MachineMoveApp $app, ?string $error): void
    {
        $app->forceFill(['state' => 'rolled_back', 'error' => $error])->save();
        $move = $app->move;
        $domains = Deploys::lastDeploy($move->from, $app->name)?->command['job']['domains'] ?? [];
        DB::afterCommit(function () use ($move, $app, $domains) {
            if ((array) $domains === [] || ! $this->dns->connected($move->workspace_id)) {
                return;
            }
            try {
                $this->dns->point($move->from, $app->name, (array) $domains, null, $move->user);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Removes what a cancelled move deployed on the destination, once each
     * deploy has ended and the destination has reported what it runs since.
     * An app is removed once every removal succeeded; a removal that fails
     * is tried again after the next scan, then left to the user.
     */
    private function cleanUp(MachineMove $move): void
    {
        $this->step(function () use ($move) {
            $move = MachineMove::query()->lockForUpdate()->find($move->id);
            if ($move === null || $move->whole() || $move->state !== 'cancelled') {
                return;
            }
            $user = $move->user ?? $move->workspace->owner;
            if ($user === null) {
                return;
            }
            $to = $move->to;
            foreach ($move->apps as $app) {
                if ($app->state !== 'removing') {
                    continue;
                }
                $job = $app->deploy_job_id === null ? null : DaemonJob::query()->find($app->deploy_job_id);
                if ($job !== null && $job->isActive() && ! $job->isStale()) {
                    continue;
                }
                $since = $job->finished_at ?? $job?->updated_at;

                $removals = $app->removals;
                if ($removals !== null) {
                    $sent = DaemonJob::query()->whereKey($removals['jobs'])->get();
                    if ($sent->contains(fn (DaemonJob $j) => $j->isActive() && ! $j->isStale())) {
                        continue;
                    }
                    if ($removals['complete'] && $sent->count() === count($removals['jobs']) && $sent->every(fn (DaemonJob $j) => $j->state === 'succeeded')) {
                        $app->forceFill(['state' => 'removed', 'removals' => null, 'error' => null])->save();

                        continue;
                    }
                    $why = (string) ($sent->first(fn (DaemonJob $j) => $j->state !== 'succeeded')?->error['message'] ?? $app->error ?? self::say('The job didn’t finish.'));
                    if ($removals['tries'] >= self::TRIES) {
                        $app->forceFill(['state' => 'failed', 'error' => self::say(':app couldn’t be removed from :to: :error Remove it from :to’s page.', ['app' => $app->name, 'to' => $to->name, 'error' => $why])])->save();

                        continue;
                    }
                    $app->forceFill(['error' => $why])->save();
                    // Tried again once the destination has said what's left.
                    $since = $sent->map(fn (DaemonJob $j) => $j->finished_at ?? $j->updated_at)->push($since)->filter()->max();
                }

                if ($since !== null && ($to->inventory_scanned_at === null || $to->inventory_scanned_at->lt($since))) {
                    $this->queue->rescan($to, $user);

                    continue;
                }
                if (($reason = $this->queue->unavailable($to)) !== null) {
                    $app->forceFill(['error' => $reason])->save();

                    continue;
                }

                $containers = array_values(array_filter(Placement::containers($to, $app->name), fn (array $s) => is_string($s['key'] ?? null) && ($s['details']['managed'] ?? null) === 'true'));
                if ($containers === []) {
                    $app->forceFill(['state' => 'removed', 'removals' => null, 'error' => null])->save();

                    continue;
                }
                usort($containers, fn (array $a, array $b) => AppReleases::retired($to, $b) <=> AppReleases::retired($to, $a));
                $ids = [];
                $complete = true;
                try {
                    foreach ($containers as $i => $container) {
                        // The data goes with the last of them: it's the copy this move made.
                        $ids[] = $this->send($to, $user, 'service_remove', [
                            'type' => 'service_remove',
                            'service' => $container['key'],
                            'delete_data' => $i === count($containers) - 1,
                            'delete_adopted_volumes' => false,
                        ], $container['key'])->id;
                    }
                } catch (RuntimeException $e) {
                    $complete = false;
                    $app->forceFill(['error' => $e->getMessage()])->save();
                }
                $app->forceFill(['removals' => ['jobs' => $ids, 'tries' => ($removals['tries'] ?? 0) + 1, 'complete' => $complete]])->save();
            }

            $problems = [];
            $this->closePorts($move, $user, $problems);
            if ($problems !== []) {
                $move->forceFill(['error' => implode(' ', $problems)])->save();
            }
        });
    }

    /**
     * A rollback: the copies the move deployed on the destination stop once
     * they've let go of the domains and the destination has said what runs
     * there since. They're kept, with anything written to them after the
     * switch-over, and scaling leaves them stopped. True once they have, or
     * couldn't be, which is reported.
     *
     * @param  list<string>  $problems
     */
    private function stopCopies(MachineMove $move, User $user, array &$problems): bool
    {
        $to = $move->to;
        $entries = $move->destination_stopped;
        if ($entries === null) {
            $running = [];
            foreach ($move->apps as $app) {
                foreach (self::containers($to, $app->name) as $service) {
                    if (($service['status'] ?? null) === 'running') {
                        $running[] = (string) $service['key'];
                    }
                }
            }
            $offline = $this->queue->unavailable($to) !== null;
            $since = DaemonJob::query()->where('machine_id', $to->id)->where('kind', 'deploy')->whereIn('service', $move->apps->pluck('name'))->max('finished_at');
            if (! $offline && ($to->inventory_scanned_at === null || (is_string($since) && $to->inventory_scanned_at->lt(CarbonImmutable::parse($since))))) {
                $this->queue->rescan($to, $user);

                return false;
            }
            $entries = [];
            foreach ($running as $key) {
                try {
                    $job = $offline ? null : $this->send($to, $user, 'service_action', ['type' => 'service_action', 'service' => $key, 'action' => 'stop'], $key)->id;
                } catch (RuntimeException) {
                    $job = null;
                }
                $entries[] = ['key' => $key, 'job' => $job];
            }
            $move->forceFill(['destination_stopped' => $entries])->save();
        }

        $stops = $this->stops($entries);
        if ($stops === 'waiting') {
            return false;
        }
        if ($stops === 'failed') {
            $problems[] = self::say('Some of the apps this move deployed on :to couldn’t be stopped. Stop them from :to’s page.', ['to' => $to->name]);
        }

        return true;
    }

    /**
     * A cancel or a rollback: the ports the move opened on the destination
     * close again, one at a time, as they opened. A port that was already
     * open there is left open. One that won't close is reported and left.
     * True once none is left to close.
     *
     * @param  list<string>  $problems
     */
    private function closePorts(MachineMove $move, User $user, array &$problems): bool
    {
        $entries = $move->firewall ?? [];
        $waiting = false;
        foreach ($entries as $i => $entry) {
            if (! in_array($entry['state'], ['opening', 'closing'], true)) {
                continue;
            }
            $job = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
            if ($job !== null && $job->isActive() && ! $job->isStale()) {
                $waiting = true;

                continue;
            }
            $ok = $job?->state === 'succeeded';
            $entries[$i] = match (true) {
                $entry['state'] === 'opening' => ['state' => $ok ? 'opened' : 'failed', 'error' => $ok ? null : mb_substr((string) ($job?->error['message'] ?? self::say('The port couldn’t be opened.')), 0, 500)] + $entry,
                $ok => ['state' => 'closed', 'error' => null] + $entry,
                default => ['state' => 'opened', 'left' => true, 'error' => mb_substr((string) ($job?->error['message'] ?? self::say('The port couldn’t be closed.')), 0, 500)] + $entry,
            };
        }

        if (! $waiting) {
            foreach ($entries as $i => $entry) {
                [$port, $proto] = explode('/', $entry['rule']);
                // SSH stays open whatever opened it: closing it could lock everyone out.
                if ($entry['state'] !== 'opened' || $entry['job'] === null || ($entry['left'] ?? false) || (int) $port === 22) {
                    continue;
                }
                if (($offline = $this->queue->unavailable($move->to)) !== null) {
                    $entries[$i] = ['left' => true, 'error' => mb_substr($offline, 0, 500)] + $entry;

                    continue;
                }
                try {
                    $job = $this->send($move->to, $user, 'firewall_rule', MachineFirewallController::job('close', (int) $port, $proto), null, 120);
                    $entries[$i] = ['state' => 'closing', 'job' => $job->id] + $entry;
                    Activity::record($move->workspace_id, 'machine.firewall', $move->to->name, $move->to, $user, ['action' => 'close', 'port' => $entry['rule']]);
                    $waiting = true;
                } catch (RuntimeException $e) {
                    $entries[$i] = ['left' => true, 'error' => mb_substr($e->getMessage(), 0, 500)] + $entry;
                }
                break;
            }
        }
        $move->forceFill(['firewall' => $entries])->save();

        if (collect($entries)->contains(fn (array $e) => $e['left'] ?? false)) {
            $problems[] = self::say('Some ports this move opened on :to couldn’t be closed again. Close them in its firewall yourself.', ['to' => $move->to->name]);
        }

        return ! $waiting;
    }

    /**
     * The move's ports without those it never got to open.
     *
     * @param  list<array{rule: string, state: string, job: string|null, error: string|null, left?: bool}>|null  $entries
     * @return list<array{rule: string, state: string, job: string|null, error: string|null, left?: bool}>|null
     */
    private static function unopened(?array $entries): ?array
    {
        return $entries === null ? null : array_values(array_filter($entries, fn (array $e) => $e['state'] !== 'waiting'));
    }

    /** Whether the machine's firewall already lets the port in, by a rule of any kind. */
    private static function allowedOn(Machine $machine, string $rule): bool
    {
        [$port, $proto] = explode('/', $rule);
        foreach (Firewall::report($machine)['rules'] ?? [] as $entry) {
            if (! is_array($entry) || ($entry['verdict'] ?? 'allow') !== 'allow' || ! in_array($entry['proto'] ?? null, [null, $proto], true)) {
                continue;
            }
            foreach ((array) ($entry['ports'] ?? []) as $range) {
                if (is_array($range) && (int) $port >= (int) ($range['start'] ?? 0) && (int) $port <= (int) ($range['end'] ?? $range['start'] ?? 0)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stops the source's apps answering pushes while they switch over, so a
     * push can't start them again there. What each was set to is kept, for
     * the destination at the switch-over or the source on a rollback.
     *
     * @return array{state: string, apps: array<string, bool>, hooks: list<int>, docker_hub: list<int>}
     */
    private function holdPushes(MachineMove $move): array
    {
        $from = $move->from;
        $settings = $from->app_settings ?? [];
        $apps = [];
        foreach ($move->apps as $app) {
            $apps[$app->name] = (bool) ($settings[$app->name]['deploy_on_push'] ?? false);
            if ($apps[$app->name]) {
                $settings[$app->name]['deploy_on_push'] = false;
            }
        }
        $from->forceFill(['app_settings' => $settings])->save();

        return ['state' => 'held', 'apps' => $apps, 'hooks' => [], 'docker_hub' => []];
    }

    /**
     * The apps now live on the destination: their settings, deploys on push
     * and deploy hooks go with them, so a push deploys where they run.
     *
     * @return array{state: string, apps: array<string, bool>, hooks: list<int>, docker_hub: list<int>}|null
     */
    private function handOver(MachineMove $move): ?array
    {
        $handover = $move->handover;
        if ($handover === null || $handover['state'] !== 'held') {
            return $handover;
        }
        [$from, $to] = [$move->from, $move->to];
        $source = $from->app_settings ?? [];
        $target = $to->app_settings ?? [];
        foreach ($handover['apps'] as $app => $push) {
            // Stopped on the source is about the source's release, not the destination's.
            $target[$app] = [...($target[$app] ?? []), ...Arr::except($source[$app] ?? [], ['stopped']), 'deploy_on_push' => $push];
        }
        $to->forceFill(['app_settings' => $target])->save();

        foreach ([AppDeployHook::class => 'hooks', DockerHubApp::class => 'docker_hub'] as $model => $key) {
            foreach ($model::query()->where('machine_id', $from->id)->whereIn('service', array_keys($handover['apps']))->get() as $row) {
                if (! $model::query()->where('machine_id', $to->id)->where('service', $row->service)->exists()) {
                    $row->forceFill(['machine_id' => $to->id])->save();
                    $handover[$key][] = $row->id;
                }
            }
        }

        return ['state' => 'handed'] + $handover;
    }

    /** A rollback: deploys on push and deploy hooks answer on the source again, as they did before the switch-over. */
    private function giveBackPushes(MachineMove $move): void
    {
        $handover = $move->handover;
        if ($handover === null || $handover['state'] === 'returned') {
            return;
        }
        [$from, $to] = [$move->from, $move->to];
        $source = $from->app_settings ?? [];
        foreach ($handover['apps'] as $app => $push) {
            if ($push) {
                $source[$app] = [...($source[$app] ?? []), 'deploy_on_push' => true];
            }
        }
        $from->forceFill(['app_settings' => $source])->save();

        if ($handover['state'] === 'handed') {
            $target = $to->app_settings ?? [];
            foreach (array_keys($handover['apps']) as $app) {
                if (isset($target[$app])) {
                    $target[$app]['deploy_on_push'] = false;
                }
            }
            $to->forceFill(['app_settings' => $target])->save();
            AppDeployHook::query()->whereKey($handover['hooks'])->where('machine_id', $to->id)->update(['machine_id' => $from->id]);
            DockerHubApp::query()->whereKey($handover['docker_hub'])->where('machine_id', $to->id)->update(['machine_id' => $from->id]);
        }
        $move->forceFill(['handover' => ['state' => 'returned'] + $handover])->save();
    }

    /** A move that failed stopping the destination's apps: stops that didn't go through are sent again. */
    private function quietAgain(MachineMove $move, User $user): void
    {
        $quieted = $move->destination_stopped ?? [];
        foreach ($quieted as $i => $entry) {
            $job = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
            if ($job?->state === 'succeeded' || ($job !== null && $job->isActive() && ! $job->isStale())) {
                continue;
            }
            $quieted[$i]['job'] = $this->send($move->to, $user, 'service_action', ['type' => 'service_action', 'service' => $entry['key'], 'action' => 'stop'], $entry['key'])->id;
        }
        $move->forceFill(['destination_stopped' => $quieted])->save();
    }

    /**
     * What runs on the destination for the moved apps, other than the
     * databases the move restores into: what could be using those databases
     * while they're restored. Nothing when the move copies no database.
     *
     * @return list<string> inventory keys
     */
    private static function writersOn(Machine $to, MachineMove $move): array
    {
        $databases = [];
        foreach ($move->apps as $app) {
            foreach ($app->copies as $copy) {
                if (in_array($copy->method, MachineMoveCopy::DUMPS, true) && ($key = self::keyOf($to, $copy->container)) !== null) {
                    $databases[] = $key;
                }
            }
        }
        if ($databases === []) {
            return [];
        }
        $keys = [];
        foreach ($move->apps as $app) {
            foreach (self::containers($to, $app->name) as $service) {
                if (($service['status'] ?? null) === 'running' && ! in_array($service['key'], $databases, true)) {
                    $keys[] = (string) $service['key'];
                }
            }
        }

        return $keys;
    }

    /** A move that failed stopping the source: stops that didn't go through are sent again. */
    private function stopAgain(MachineMove $move, User $user): void
    {
        $stopped = $move->stopped ?? [];
        foreach ($stopped as $i => $entry) {
            $job = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
            if ($job?->state === 'succeeded' || ($job !== null && $job->isActive() && ! $job->isStale())) {
                continue;
            }
            $stopped[$i]['job'] = $this->send($move->from, $user, 'service_action', ['type' => 'service_action', 'service' => $entry['key'], 'action' => 'stop'], $entry['key'])->id;
        }
        $move->forceFill(['stopped' => $stopped])->save();
    }

    private function deploy(MachineMove $move, MachineMoveApp $app, User $user, bool $withDomains): void
    {
        $spec = Deploys::lastDeploy($move->from, $app->name)?->command['job'] ?? null;
        if (! is_array($spec)) {
            $app->forceFill(['state' => 'failed', 'error' => self::say('ServerOS no longer has a deploy of it on :from.', ['from' => $move->from->name])])->save();

            return;
        }
        if (! $withDomains) {
            $spec['domains'] = [];
        }
        unset($spec['snapshot_before'], $spec['snapshot_also']);
        // The version the source runs, which a rollback there may have made
        // older than its last deploy: the copied data is that version's.
        if (! AppDeploys::isImage($spec)) {
            $spec['commit'] = AppDeploys::liveCommit($move->from, $app->name, $spec);
        }
        // The destination fetches uploaded code from the panel, which serves
        // an upload only before its expiry: keep it, as prune would.
        $upload = DeploySource::fromRepoUrl(is_string($spec['repo'] ?? null) ? $spec['repo'] : null);
        if ($upload?->onHand() ?? false) {
            $upload->forceFill(['expires_at' => now()->addHours(DeploySource::KEEP_HOURS)])->save();
        }

        try {
            $job = $this->queue->deploy($move->to, $user, $spec);
            $this->queued[] = $job;
            $app->forceFill(['state' => $withDomains ? 'deploying_domains' : 'deploying', 'deploy_job_id' => $job->id, 'error' => null])->save();
        } catch (RuntimeException $e) {
            $app->forceFill(['state' => 'failed', 'error' => $e->getMessage()])->save();
        }
    }

    private function setUpReceiver(MachineMove $move, User $user): void
    {
        $pair = $this->keys->generate();
        $move->forceFill(['private_key' => $pair['private'], 'public_key' => $pair['public'], 'host_key' => null, 'receiver_state' => 'setting_up', 'receiver_tries' => 0])->save();

        try {
            $job = $this->send($move->to, $user, 'backup_receiver', [
                'type' => 'backup_receiver',
                'public_keys' => [...self::otherKeys($move), $pair['public']],
            ], null, 120);
            $move->forceFill(['receiver_job_id' => $job->id])->save();
        } catch (RuntimeException $e) {
            $move->forceFill(['receiver_state' => 'failed', 'error' => $e->getMessage()])->save();
        }
    }

    /**
     * Takes the move's key off the destination's receiver, keeping every
     * other key it has. It's revoked once the destination confirms; until
     * then moves:tick sends it again whenever the last try didn't get there.
     * A try the destination turned down is sent again at once, then after 2,
     * 4, 8 minutes and so on, up to a day apart, and after a few the move
     * says so, as a key left allowed in is worth knowing about.
     */
    private function revoke(MachineMove $move, User $user): void
    {
        if (! in_array($move->receiver_state, ['setting_up', 'ready', 'failed', 'revoking'], true)) {
            return;
        }
        if ($move->receiver_state === 'revoking' && $move->receiver_job_id !== null) {
            $job = DaemonJob::query()->find($move->receiver_job_id);
            if ($job?->state === 'succeeded') {
                $move->forceFill(['receiver_state' => 'revoked', 'error' => $move->error === self::keyLeft($move) ? null : $move->error])->save();

                return;
            }
            if ($job !== null && $job->isActive() && ! $job->isStale()) {
                return;
            }
            $tries = $move->receiver_tries;
            $wait = $tries <= 1 ? 0 : min(self::REVOKE_WAIT_MAX, 2 ** ($tries - 1));
            $last = $job->finished_at ?? $job?->updated_at;
            if ($last !== null && $last->gt(now()->subMinutes($wait))) {
                return;
            }
            if ($tries >= self::TRIES && $move->error === null) {
                $move->forceFill(['error' => self::keyLeft($move)])->save();
            }
        }
        // Not now: a job to an offline machine would only be refused.
        if ($this->queue->unavailable($move->to) !== null) {
            $move->forceFill(['receiver_state' => 'revoking', 'receiver_job_id' => null])->save();

            return;
        }
        try {
            $job = $this->send($move->to, $user, 'backup_receiver', [
                'type' => 'backup_receiver',
                'public_keys' => self::otherKeys($move),
            ], null, 120);
            $move->forceFill(['receiver_state' => 'revoking', 'receiver_job_id' => $job->id, 'receiver_tries' => $move->receiver_tries + 1])->save();
        } catch (RuntimeException) {
            $move->forceFill(['receiver_state' => 'revoking', 'receiver_job_id' => null])->save();
        }
    }

    /** What the move says while the destination keeps turning down taking its key off. */
    private static function keyLeft(MachineMove $move): string
    {
        return self::say(':to hasn’t taken this move’s key off its backup receiver yet. ServerOS keeps trying, less often each time. Check :to’s daemon is running and up to date.', ['to' => $move->to->name]);
    }

    /** @return list<string> keys the destination's receiver keeps for its backups and other moves */
    private static function otherKeys(MachineMove $move): array
    {
        return BackupReceivers::keysFor($move->to, $move);
    }

    /** @return array<string, mixed> */
    private static function destination(MachineMove $move): array
    {
        return [
            'type' => 'sftp',
            'host' => $move->to->ip_address,
            'port' => 22,
            'user' => 'serveros-backups',
            'private_key' => $move->private_key,
            'host_key' => $move->host_key,
        ];
    }

    /** Where the source sent a snapshot, inside the destination's receiver folder. */
    private static function receivedPath(DaemonJob $job): ?string
    {
        $location = $job->result['location'] ?? null;
        $snapshot = $job->result['snapshot'] ?? null;
        if (! is_string($location) || ! is_string($snapshot) || ! str_starts_with($location, 'sftp://')) {
            return null;
        }
        $path = ltrim((string) parse_url($location, PHP_URL_PATH), '/');

        return preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $path) === 1 && str_ends_with($path, '/'.$snapshot) && strlen($path) <= 500
            ? $path : null;
    }

    /** @return list<array<string, mixed>> the app's live containers */
    private static function containers(Machine $machine, string $app): array
    {
        return array_values(array_filter(Placement::containers($machine, $app), fn (array $s) => is_string($s['key'] ?? null) && ! AppReleases::retired($machine, $s)));
    }

    /** @return list<array{service: string, container: string, method: string}> */
    private static function dataOf(Machine $machine, string $app): array
    {
        $data = [];
        foreach (self::containers($machine, $app) as $service) {
            $method = $service['details']['backup'] ?? null;
            if (is_string($method) && in_array($method, MachineMoveCopy::METHODS, true)) {
                $data[] = ['service' => (string) $service['key'], 'container' => ltrim((string) ($service['name'] ?? ''), '/'), 'method' => $method];
            }
        }

        return $data;
    }

    private static function keyOf(Machine $machine, string $container): ?string
    {
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (is_array($service) && is_string($service['key'] ?? null) && ltrim((string) ($service['name'] ?? ''), '/') === $container && ! AppReleases::retired($machine, $service)) {
                return $service['key'];
            }
        }

        return null;
    }

    /**
     * 'done', 'waiting' or 'failed': the source's apps, or the destination's,
     * stopping for the final copy. A stop the machine never answered counts
     * as failed once it's stale, so a machine that drops mid-switch doesn't
     * hold the move forever.
     *
     * @param  list<array{key: string, job: string|null}>|null  $entries
     */
    private function stops(?array $entries): string
    {
        $waiting = false;
        foreach ($entries ?? [] as $entry) {
            $job = $entry['job'] === null ? null : DaemonJob::query()->find($entry['job']);
            if ($job === null) {
                return 'failed';
            }
            if ($job->isActive() && ! $job->isStale()) {
                $waiting = true;
            } elseif ($job->state !== 'succeeded') {
                return 'failed';
            }
        }

        return $waiting ? 'waiting' : 'done';
    }

    /** @return list<array{0: string, 1: int}> job ids the move waits on, with their timeouts */
    private function inFlight(MachineMove $move): array
    {
        $ids = [];
        if ($move->receiver_state === 'setting_up' && $move->receiver_job_id !== null) {
            $ids[] = [$move->receiver_job_id, 120];
        }
        foreach ($move->apps as $app) {
            if (in_array($app->state, ['deploying', 'deploying_domains', 'removing_domains'], true) && $app->deploy_job_id !== null) {
                $ids[] = [$app->deploy_job_id, DaemonJobQueue::DEPLOY_TIMEOUT_SECS];
            }
            foreach ($app->copies as $copy) {
                if ($copy->state === 'sending' && $copy->backup_job_id !== null) {
                    $ids[] = [$copy->backup_job_id, self::DATA_TIMEOUT];
                }
                if ($copy->state === 'restoring' && $copy->restore_job_id !== null) {
                    $ids[] = [$copy->restore_job_id, self::DATA_TIMEOUT];
                }
            }
        }

        return $ids;
    }

    private function jobGone(string $id, string $error): void
    {
        MachineMove::query()->where('receiver_job_id', $id)->where('receiver_state', 'setting_up')->update(['receiver_state' => 'failed', 'error' => $error]);
        MachineMoveApp::query()->where('deploy_job_id', $id)->whereIn('state', ['deploying', 'deploying_domains'])->update(['state' => 'failed', 'error' => $error]);
        foreach (MachineMoveApp::query()->where('deploy_job_id', $id)->where('state', 'removing_domains')->get() as $app) {
            $this->domainsRemoved($app, $error);
        }
        MachineMoveCopy::query()->where('backup_job_id', $id)->where('state', 'sending')->update(['state' => 'failed', 'error' => $error]);
        MachineMoveCopy::query()->where('restore_job_id', $id)->where('state', 'restoring')->update(['state' => 'failed', 'error' => $error]);
    }

    /** @param  array<string, string>  $replace */
    private static function say(string $text, array $replace = []): string
    {
        $line = __($text, $replace);

        return is_string($line) ? $line : $text;
    }
}
