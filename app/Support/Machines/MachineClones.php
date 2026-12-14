<?php

namespace App\Support\Machines;

use App\Jobs\PointCloudflareDomains;
use App\Jobs\ResendMachineSettings;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\IntegrationDnsRecord;
use App\Models\Machine;
use App\Models\MachineMove;
use App\Models\User;
use App\Support\Backups\ReceiverKey;
use App\Support\DaemonJobQueue;
use App\Support\Health\WorkspaceHealth;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A move of a whole machine ("machine" mode of a MachineMove): everything
 * on the source is copied to a fresh destination as it is, then the
 * destination takes the source's place. It moves on as the machines report
 * jobs finished, as the destination says hello, and once a minute from
 * moves:tick:
 *
 *   copying       the destination lets the move's key send into a staging
 *                 folder (clone_receiver), and the source copies itself
 *                 there while everything runs (clone_send)
 *   ready         the copy is there; the source hasn't changed
 *   switching     the source stops and disables what writes and sends
 *                 what changed (clone_send, final), the destination puts
 *                 the copy in place and restarts (clone_apply), and once
 *                 it's back the two machine rows swap their hardware
 *                 (MachineIdentity):
 *                 the source's row, with its name, apps and settings, is
 *                 the new machine, and the destination's row is the old
 *                 one, "<name> (old)". Cloudflare records follow the address
 *   switched      done; the old machine stays stopped, its writers kept
 *                 from starting on a reboot, to roll back to
 *   rolling_back  the rows swap back, the old machine enables and starts
 *                 what the last copy stopped, and the new one stops it all
 *   completed, rolled_back, cancelled (the copy is cleared off the
 *   destination) or failed (tried again, or cancelled or rolled back)
 *
 * Each step runs in one transaction with the move locked, and the jobs it
 * queues go out once it commits.
 *
 * @phpstan-import-type Clone from MachineMove
 * @phpstan-import-type CloneStart from MachineMove
 * @phpstan-import-type CloneDest from MachineMove
 */
final class MachineClones
{
    /** @var list<string> the daemon jobs a machine move sends */
    public const array KINDS = ['clone_receiver', 'clone_send', 'clone_apply', 'clone_stop', 'clone_start', 'clone_cleanup'];

    /** How long the destination has to say hello again after it restarts with the copy. */
    public const int RESTART_WAIT_MINUTES = 10;

    /**
     * How long the daemon gives each job. A copy (either round) can take
     * hours on a big machine; putting it in place is hard links, so minutes;
     * the rest are quick. Setting up the receiver may install rsync first.
     */
    private const int RECEIVER_TIMEOUT = 600;

    private const int SEND_TIMEOUT = 6 * 3600;

    private const int APPLY_TIMEOUT = 30 * 60;

    private const int UNITS_TIMEOUT = 300;

    /** Times clearing the copy off the destination is tried before it's left to the user. */
    private const int TRIES = 3;

    /** How long after a move ends the tick still finishes clearing up after it. */
    private const int LEFTOVER_DAYS = 30;

    /** @var list<DaemonJob> jobs queued by the step running now */
    private array $queued = [];

    private bool $settling = false;

    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly ReceiverKey $keys,
    ) {}

    /**
     * Starts copying. MachineMoves::start has checked the move can.
     *
     * @throws RuntimeException
     */
    public function start(Machine $from, Machine $to, User $user): MachineMove
    {
        $pair = $this->keys->generate();
        $move = $this->step(function () use ($from, $to, $user, $pair) {
            // Both machines are locked, so two starts at once can't both get past this.
            Machine::query()->whereKey([$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
            if (($reason = MachineMoves::busy($from, $to)) !== null) {
                throw new RuntimeException($reason);
            }
            $move = MachineMove::query()->create([
                'workspace_id' => $from->workspace_id,
                'from_machine_id' => $from->id,
                'to_machine_id' => $to->id,
                'user_id' => $user->id,
                'state' => 'copying',
                'mode' => 'machine',
            ]);
            $move->forceFill([
                'private_key' => $pair['private'],
                'public_key' => $pair['public'],
                'clone' => ['step' => 'receiver', 'job' => null, 'finals' => [], 'applies' => [], 'swapped' => false, 'to_name' => $to->name],
            ])->save();
            $this->forward($move, $user);
            Activity::record($move->workspace_id, 'machine.move_start', $from->name, $from, $user, ['to' => $to->name, 'mode' => 'machine']);

            return $move;
        });

        return $move;
    }

    /** @throws RuntimeException */
    public function switchOver(MachineMove $move, User $user): void
    {
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if ($locked->state !== 'ready') {
                throw new RuntimeException(self::say('Only a move that’s ready can switch over.'));
            }
            foreach ([$locked->from, $locked->to] as $machine) {
                if (($reason = $this->queue->unavailableReason($machine)) !== null) {
                    throw new RuntimeException(self::say($reason[0], $reason[1]));
                }
            }
            $locked->forceFill([
                'state' => 'switching',
                'round' => 2,
                'clone' => ['step' => 'final', 'job' => null] + self::clone($locked),
                'error' => null,
            ])->save();
            Activity::record($locked->workspace_id, 'machine.move_switch', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name, 'mode' => 'machine']);
        });

        $this->advance($move);
    }

    /**
     * Puts everything back on the old machine: the rows swap back if they
     * had, the old machine enables and starts what the last copy stopped and
     * disabled (tried again until it has, if it's offline), and the new one
     * stops everything the copy brought, now or once it's back.
     *
     * @throws RuntimeException
     */
    public function rollBack(MachineMove $move, User $user): void
    {
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if (! in_array($locked->state, ['switching', 'switched', 'failed'], true) || $locked->round !== 2) {
                throw new RuntimeException(self::say('This move can’t be rolled back.'));
            }
            $locked->forceFill([
                'state' => 'rolling_back',
                'error' => null,
                'clone' => ['back' => ['start' => null, 'dest' => null]] + self::clone($locked),
            ])->save();
            Activity::record($locked->workspace_id, 'machine.move_rollback', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name, 'mode' => 'machine']);
        });

        $this->advance($move);
    }

    /** @throws RuntimeException */
    public function finish(MachineMove $move, User $user): void
    {
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if ($locked->state !== 'switched') {
                throw new RuntimeException(self::say('Only a move that has switched over can be finished.'));
            }
            $locked->forceFill(['state' => 'completed', 'finished_at' => now()])->save();
            Activity::record($locked->workspace_id, 'machine.move_finish', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name, 'mode' => 'machine']);
        });
    }

    /**
     * Stops a move before the switch-over: a copy on its way is stopped, and
     * the destination deletes what it was sent and lets go of the move's key.
     * Nothing on the source changes.
     *
     * @throws RuntimeException
     */
    public function cancel(MachineMove $move, User $user): void
    {
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if (! in_array($locked->state, ['copying', 'ready', 'failed'], true) || $locked->round !== 1) {
                throw new RuntimeException(self::say('A move that has started switching over is rolled back instead.'));
            }
            $clone = self::clone($locked);
            $job = $clone['job'] === null ? null : DaemonJob::query()->find($clone['job']);
            if ($job !== null && $job->isActive()) {
                DB::afterCommit(fn () => $this->queue->stopWaiting($job));
            }
            $locked->forceFill([
                'state' => 'cancelled',
                'finished_at' => now(),
                'clone' => ['cleanup' => ['state' => 'waiting', 'job' => null, 'tries' => 0]] + $clone,
            ])->save();
            Activity::record($locked->workspace_id, 'machine.move_cancel', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name, 'mode' => 'machine']);
        });

        $this->advance($move);
    }

    /** @throws RuntimeException */
    public function retry(MachineMove $move, User $user): void
    {
        $this->step(function () use ($move, $user) {
            $locked = self::lock($move);
            if ($locked->state !== 'failed') {
                throw new RuntimeException(self::say('Only a move that failed can be tried again.'));
            }
            $clone = self::clone($locked);
            // A restart that took too long is waited for again (and one that's back
            // since takes over now); any other step is sent again.
            if ($clone['step'] === 'rebooting') {
                $clone['wait_from'] = now()->toIso8601String();
            } else {
                $clone['job'] = null;
            }
            $locked->forceFill(['state' => $locked->round === 1 ? 'copying' : 'switching', 'clone' => $clone, 'error' => null])->save();
            Activity::record($locked->workspace_id, 'machine.move_retry', $locked->from->name, $locked->from, $user, ['to' => $locked->to->name, 'mode' => 'machine']);
        });

        $this->advance($move);
    }

    public function jobFinished(DaemonJob $job): void
    {
        if (! in_array($job->kind, self::KINDS, true) || $job->isActive()) {
            return;
        }
        foreach (self::involving($job->machine_id) as $move) {
            $this->advance($move);
        }
    }

    /**
     * A machine's daemon said hello: a destination back from its restart
     * takes the source's place now, before its first report, and one a
     * rollback left running stops what the copy brought. Returns the row
     * the daemon belongs to now.
     */
    public function saidHello(Machine $machine): Machine
    {
        $uid = $machine->uid;
        $moves = MachineMove::query()->where('mode', 'machine')->where('to_machine_id', $machine->id)
            ->where(fn ($q) => $q->where('state', 'switching')
                ->orWhere(fn ($q) => $q->whereIn('state', ['cancelled', 'rolled_back'])->where('finished_at', '>=', now()->subDays(self::LEFTOVER_DAYS))))
            ->get();
        foreach ($moves as $move) {
            $this->advance($move);
        }

        return $moves->isEmpty() || $uid === null ? $machine : (Machine::query()->where('uid', $uid)->first() ?? $machine);
    }

    public function tick(CarbonImmutable $now): void
    {
        $moves = MachineMove::query()->where('mode', 'machine')
            ->where(fn ($q) => $q->whereIn('state', ['copying', 'switching', 'rolling_back'])
                ->orWhere(fn ($q) => $q->whereIn('state', ['cancelled', 'rolled_back'])->where('finished_at', '>=', $now->subDays(self::LEFTOVER_DAYS))))
            ->get();
        foreach ($moves as $move) {
            $this->advance($move);
        }
    }

    /**
     * What MachineMoves::present() adds for a machine move.
     *
     * @return array{step: string, progress: int|null, phase: string|null, copied: array{bytes: int|null, files: int|null}|null, lastCopy: array{bytes: int|null, files: int|null}|null, stopped: int, swapped: bool, backBy: string|null, oldName: string, domains: array{tunnel: bool, cloudflare: list<string>, manual: list<string>}|null}
     */
    public static function present(MachineMove $move): array
    {
        $clone = self::clone($move);
        $job = $clone['job'] === null ? null : DaemonJob::query()->find($clone['job']);
        $live = $job !== null && $job->isActive();
        $domains = $clone['domains'] ?? (in_array($move->state, ['copying', 'ready', 'switching', 'failed'], true) ? MachineCloneCheck::domains($move->from) : null);
        $since = $clone['wait_from'] ?? $clone['waiting_since'] ?? null;

        return [
            'step' => $clone['step'],
            'progress' => $live ? $job->progress : null,
            'phase' => $live ? $job->phase : null,
            'copied' => isset($clone['sent']) ? ['bytes' => $clone['sent']['bytes'], 'files' => $clone['sent']['files']] : null,
            'lastCopy' => isset($clone['final']) ? ['bytes' => $clone['final']['bytes'], 'files' => $clone['final']['files']] : null,
            'stopped' => count(self::stopped($clone)),
            'swapped' => $clone['swapped'],
            'backBy' => $clone['step'] === 'rebooting' && $since !== null ? CarbonImmutable::parse($since)->addMinutes(self::RESTART_WAIT_MINUTES)->toIso8601String() : null,
            'oldName' => $clone['swapped'] ? $move->to->name : MachineCloneCheck::oldName($move->from),
            'domains' => $domains,
        ];
    }

    /**
     * Runs one step in a transaction, with the jobs it queues sent once it
     * commits. A job the gateway refuses then moves the move on at once.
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

    private function advance(MachineMove $move): void
    {
        $this->step(function () use ($move) {
            $move = MachineMove::query()->lockForUpdate()->find($move->id);
            if ($move === null || ! $move->whole() || $move->clone === null) {
                return;
            }
            $user = $move->user ?? $move->workspace->owner;
            if ($user === null) {
                return;
            }
            match ($move->state) {
                'copying', 'switching' => $this->forward($move, $user),
                'rolling_back' => $this->backward($move, $user),
                'cancelled' => $this->clearUp($move, $user),
                'rolled_back' => $this->stopLeftovers($move, $user),
                default => null,
            };
        });
    }

    /** Copying, and switching over: each step's job is sent, waited for, and leads to the next. */
    private function forward(MachineMove $move, User $user): void
    {
        foreach (range(1, 4) as $pass) {
            $clone = self::clone($move);
            $step = $clone['step'];
            if ($step === 'rebooting') {
                $this->awaitRestart($move);

                return;
            }
            if (! in_array($step, ['receiver', 'sending', 'final', 'applying'], true)) {
                return;
            }
            $job = $clone['job'] === null ? null : DaemonJob::query()->find($clone['job']);
            if ($job === null) {
                $this->sendStep($move, $user, $step);

                return;
            }
            if ($job->isActive()) {
                if ($this->overdue($job)) {
                    $this->fail($move, self::say(':machine stopped reporting on the job, so the move can’t tell how it went. Try again once it’s back.', ['machine' => $job->machine->name]));
                }

                return;
            }
            if ($job->state !== 'succeeded') {
                $this->fail($move, $this->failure($move, $step, $job));

                return;
            }
            if (! $this->stepDone($move, $step, $job)) {
                return;
            }
        }
    }

    /** Sends the job for a step: what the step waits on next. */
    private function sendStep(MachineMove $move, User $user, string $step): void
    {
        $clone = self::clone($move);
        // The account the receiver said to send as.
        $account = $clone['receiver']['user'] ?? null;
        if (in_array($step, ['sending', 'final'], true) && $account === null) {
            $this->fail($move, self::say(':to didn’t say which account to send the copy to.', ['to' => $move->to->name]));

            return;
        }
        try {
            $job = match ($step) {
                'receiver' => $this->send($move->to, $user, 'clone_receiver', ['type' => 'clone_receiver', 'public_key' => (string) $move->public_key], self::RECEIVER_TIMEOUT),
                'sending', 'final' => $this->send($move->from, $user, 'clone_send', [
                    'type' => 'clone_send',
                    'host' => (string) $move->to->ip_address,
                    'port' => 22,
                    'user' => (string) $account,
                    'private_key' => (string) $move->private_key,
                    'host_key' => (string) $move->host_key,
                    'final' => $step === 'final',
                ], self::SEND_TIMEOUT),
                default => $this->send($move->to, $user, 'clone_apply', ['type' => 'clone_apply', 'reboot' => true], self::APPLY_TIMEOUT),
            };
        } catch (RuntimeException $e) {
            $this->fail($move, $e->getMessage());

            return;
        }
        $clone['job'] = $job->id;
        if ($step === 'final') {
            $clone['finals'] = [...$clone['finals'], $job->id];
        }
        if ($step === 'applying') {
            $clone['applies'] = [...$clone['applies'], $job->id];
            // How the destination's restart is told from a hello before it.
            $boot = $move->to->facts['boot_ts'] ?? null;
            $clone['boot_ts'] = is_numeric($boot) ? (int) $boot : null;
        }
        $move->forceFill(['clone' => $clone])->save();
    }

    /** A step's job succeeded: true when the next step's job is to go out now. */
    private function stepDone(MachineMove $move, string $step, DaemonJob $job): bool
    {
        $clone = self::clone($move);
        $result = $job->result ?? [];
        $int = fn (string $key) => is_numeric($result[$key] ?? null) ? (int) $result[$key] : null;
        $stats = ['bytes' => $int('bytes'), 'files' => $int('files'), 'seconds' => $int('seconds')];

        if ($step === 'receiver') {
            if (($problem = $this->receiverProblem($move, $result)) !== null) {
                $this->fail($move, $problem);

                return false;
            }
            $move->forceFill([
                'host_key' => mb_substr((string) $result['host_key'], 0, 1000),
                'clone' => ['step' => 'sending', 'job' => null, 'receiver' => [
                    'user' => mb_substr((string) $result['user'], 0, 64),
                    'staging' => is_string($result['staging'] ?? null) ? mb_substr($result['staging'], 0, 255) : null,
                    'free_bytes' => $int('free_bytes'),
                ]] + $clone,
            ])->save();

            return true;
        }
        if ($step === 'sending') {
            $move->forceFill(['state' => 'ready', 'clone' => ['step' => 'ready', 'job' => null, 'sent' => $stats] + $clone])->save();

            return false;
        }
        if ($step === 'final') {
            $move->forceFill(['clone' => ['step' => 'applying', 'job' => null, 'final' => $stats] + $clone])->save();

            return true;
        }
        $move->forceFill(['clone' => [
            'step' => 'rebooting',
            'job' => null,
            'waiting_since' => now()->toIso8601String(),
            'wait_from' => now()->toIso8601String(),
            'rebooting' => ($result['rebooting'] ?? true) !== false,
        ] + $clone])->save();

        return true;
    }

    /**
     * What the destination said it is, checked again: the same OS and
     * architecture as the source, room for everything, a host key, and the
     * account the copy is sent as (the receiver's own, whatever it's called).
     *
     * @param  array<string, mixed>  $result
     */
    private function receiverProblem(MachineMove $move, array $result): ?string
    {
        if (! is_string($result['host_key'] ?? null) || $result['host_key'] === '') {
            return self::say(':to didn’t say which host key it answers with.', ['to' => $move->to->name]);
        }
        if (! is_string($result['user'] ?? null) || trim($result['user']) === '') {
            return self::say(':to didn’t say which account to send the copy to.', ['to' => $move->to->name]);
        }
        $os = MachineCloneCheck::os($move->from);
        $theirs = is_array($result['os'] ?? null) && is_string($result['os']['id'] ?? null) && is_string($result['os']['version_id'] ?? null) && is_string($result['arch'] ?? null)
            ? [strtolower($result['os']['id']), $result['os']['version_id'], strtolower($result['arch'])] : null;
        if ($os !== null && $theirs !== null && $os !== $theirs) {
            return self::say(':from runs :os and :to runs :other. A whole machine moves only to one with the same OS release and architecture.', [
                'from' => $move->from->name, 'os' => implode(' ', $os), 'to' => $move->to->name, 'other' => implode(' ', $theirs),
            ]);
        }
        $used = MachineCloneCheck::used($move->from);
        $free = is_numeric($result['free_bytes'] ?? null) ? (int) $result['free_bytes'] : null;
        if ($used !== null && $free !== null && $free < (int) ceil($used * MachineCloneCheck::HEADROOM)) {
            return self::say(':to has :free free, and everything on :from takes :used. Pick a machine with more disk.', [
                'to' => $move->to->name, 'free' => WorkspaceHealth::bytes($free), 'from' => $move->from->name, 'used' => WorkspaceHealth::bytes($used),
            ]);
        }

        return null;
    }

    /** Why a step's job didn't succeed, for the person. */
    private function failure(MachineMove $move, string $step, DaemonJob $job): string
    {
        $error = mb_substr((string) ($job->error['message'] ?? self::say('The job didn’t finish.')), 0, 1000);
        $names = ['from' => $move->from->name, 'to' => $move->to->name, 'error' => $error];

        return match ($step) {
            'receiver' => self::say(':to couldn’t be set up to receive the copy: :error', $names),
            'sending' => self::say('Copying :from to :to failed: :error', $names),
            'final' => self::say('The last copy failed: :error :from starts what it stopped again, so nothing has changed. Try again, or roll back.', $names),
            default => self::say(':to couldn’t put the copy in place: :error Try again, or roll back to start :from’s services again.', $names),
        };
    }

    /**
     * The destination restarts with the copy in place. Once its daemon has
     * said hello again since, from a new boot, it takes the source's place;
     * one that isn't back in time fails the move.
     */
    private function awaitRestart(MachineMove $move): void
    {
        $clone = self::clone($move);
        $to = Machine::query()->find($move->to_machine_id);
        $since = CarbonImmutable::parse((string) ($clone['waiting_since'] ?? now()->toIso8601String()));
        $boot = $clone['boot_ts'] ?? null;
        $back = $to !== null && $to->isOnline() && $to->connected_at !== null && $to->connected_at->gt($since)
            && (! ($clone['rebooting'] ?? true) || $boot === null || (int) ($to->facts['boot_ts'] ?? 0) !== $boot);
        if ($back) {
            $this->takeOver($move);

            return;
        }
        if (CarbonImmutable::parse($clone['wait_from'] ?? $since->toIso8601String())->lt(now()->subMinutes(self::RESTART_WAIT_MINUTES))) {
            $this->fail($move, self::say(':to didn’t come back within :minutes minutes of restarting. Check it at your provider. Once it’s back, try again, or roll back to start :from’s services again.', [
                'to' => $move->to->name, 'minutes' => (string) self::RESTART_WAIT_MINUTES, 'from' => $move->from->name,
            ]));
        }
    }

    /**
     * The swap: the source's row describes the new machine and the
     * destination's the old one, named after the source. The source's
     * Cloudflare records follow its new address.
     */
    private function takeOver(MachineMove $move): void
    {
        [$from, $to] = [$move->from, $move->to];
        MachineIdentity::swap($from, $to);
        $to->forceFill(['name' => MachineCloneCheck::oldName($from)])->save();
        $move->forceFill([
            'state' => 'switched',
            'switched_at' => now(),
            'error' => null,
            'clone' => ['step' => 'switched', 'swapped' => true, 'domains' => MachineCloneCheck::domains($from)] + self::clone($move),
        ])->save();
        self::repoint($from);
        self::resend($from, $to);
    }

    /** One pass of a rollback: done once the old machine has its services back and the new one is told to stop its own. */
    private function backward(MachineMove $move, User $user): void
    {
        $clone = self::clone($move);
        // A last copy or a step putting it in place that's still going finishes first:
        // it may stop more on the old machine, or start the copy on the new one.
        foreach ([...$clone['finals'], ...$clone['applies']] as $id) {
            $job = DaemonJob::query()->find($id);
            if ($job !== null && $job->isActive() && ! $this->overdue($job)) {
                $move->forceFill(['error' => self::say('Rolling back once :machine has finished what it’s doing.', ['machine' => $job->machine->name])])->save();

                return;
            }
        }

        [$from, $to] = [$move->from, $move->to];
        if ($clone['swapped']) {
            MachineIdentity::swap($from, $to);
            $to->forceFill(['name' => (string) ($clone['to_name'] ?? $to->name)])->save();
            $clone['swapped'] = false;
            $move->forceFill(['clone' => $clone])->save();
            self::repoint($from);
            self::resend($from, $to);
        }

        $done = true;
        $problems = [];
        $back = $clone['back'] ?? ['start' => null, 'dest' => null];

        // The old machine enables and starts what the last copy stopped and disabled.
        $units = self::stopped($clone);
        $start = $back['start'];
        if ($units !== [] && ($start['state'] ?? null) !== 'done') {
            $job = ($start['job'] ?? null) === null ? null : DaemonJob::query()->find($start['job']);
            $offline = $this->queue->unavailable($from);
            if ($job !== null && $job->isActive() && ! $this->overdue($job)) {
                $done = false;
            } elseif ($job !== null && ! in_array($job->state, ['queued', 'running', 'refused'], true)) {
                $start = $job->state === 'succeeded'
                    ? ['state' => 'done', 'job' => $job->id, 'failed' => self::failedUnits($job)]
                    : ['state' => 'done', 'job' => $job->id, 'error' => mb_substr((string) ($job->error['message'] ?? self::say('The job didn’t finish.')), 0, 500)];
            } elseif ($offline !== null) {
                $done = false;
                $problems[] = self::say(':from is offline. What it stopped for the last copy starts once it’s back.', ['from' => $from->name]);
            } else {
                try {
                    $start = ['state' => 'starting', 'job' => $this->send($from, $user, 'clone_start', ['type' => 'clone_start', 'units' => $units], self::UNITS_TIMEOUT)->id];
                } catch (RuntimeException $e) {
                    $problems[] = $e->getMessage();
                }
                $done = false;
            }
        }
        $failed = $start['failed'] ?? [];
        if ($failed !== []) {
            $problems[] = self::say('These didn’t start on :from, so start them yourself: :list', ['from' => $from->name, 'list' => implode('; ', $failed)]);
        }
        if (is_string($start['error'] ?? null)) {
            $problems[] = self::say(':from couldn’t start what it stopped for the last copy: :error Start it yourself.', ['from' => $from->name, 'error' => $start['error']]);
        }

        // The new machine stops what the copy brought, and clears what's left of it.
        $dest = $this->stopDestination($move, $user, $back['dest']);
        if ($dest['state'] === 'sent') {
            $done = false;
        }
        $problems = [...$problems, ...self::destinationProblems($move, $dest)];

        $clone['back'] = ['start' => $start, 'dest' => $dest];
        $error = $problems === [] ? null : mb_substr(implode(' ', array_unique($problems)), 0, 2000);
        $move->forceFill($done
            ? ['state' => 'rolled_back', 'finished_at' => now(), 'error' => $error, 'clone' => $clone]
            : ['error' => $error, 'clone' => $clone])->save();
    }

    /**
     * Tells the new machine to stop and disable everything the copy put on
     * it (when the copy was put in place) and to clear what's left of the
     * copy. Offline, it's told once it's back.
     *
     * @param  CloneDest|null  $dest
     * @return CloneDest
     */
    private function stopDestination(MachineMove $move, User $user, ?array $dest): array
    {
        $clone = self::clone($move);
        $state = $dest['state'] ?? 'waiting';
        $jobs = $dest['jobs'] ?? [];

        if ($state === 'sent') {
            $sent = DaemonJob::query()->whereKey($jobs)->get();
            if ($sent->contains(fn (DaemonJob $j) => $j->isActive() && ! $this->overdue($j))) {
                return ['state' => 'sent', 'jobs' => $jobs];
            }
            // One that never got there is sent again.
            if ($sent->count() < count($jobs) || $sent->contains(fn (DaemonJob $j) => in_array($j->state, ['refused', 'queued', 'running'], true))) {
                $state = 'waiting';
            } else {
                $failed = $sent->first(fn (DaemonJob $j) => $j->state !== 'succeeded');

                return ['state' => 'done', 'jobs' => $jobs, 'error' => $failed === null ? null : mb_substr((string) ($failed->error['message'] ?? self::say('The job didn’t finish.')), 0, 500)];
            }
        }
        if ($state !== 'waiting' || $this->queue->unavailable($move->to) !== null) {
            return ['state' => $state, 'jobs' => $jobs, 'error' => $dest['error'] ?? null];
        }

        $jobs = [];
        try {
            if ($clone['applies'] !== []) {
                $jobs[] = $this->send($move->to, $user, 'clone_stop', ['type' => 'clone_stop', 'disable' => true], self::UNITS_TIMEOUT)->id;
            }
            $jobs[] = $this->send($move->to, $user, 'clone_cleanup', ['type' => 'clone_cleanup', 'public_key' => (string) $move->public_key], self::UNITS_TIMEOUT)->id;
        } catch (RuntimeException) {
            return ['state' => 'waiting', 'jobs' => []];
        }

        return ['state' => 'sent', 'jobs' => $jobs];
    }

    /**
     * @param  CloneDest  $dest
     * @return list<string>
     */
    private static function destinationProblems(MachineMove $move, array $dest): array
    {
        $applied = self::clone($move)['applies'] !== [];

        return array_values(array_filter([
            $dest['state'] === 'waiting' ? ($applied
                ? self::say(':to is offline. ServerOS stops everything the copy started on it once it’s back.', ['to' => $move->to->name])
                : self::say(':to is offline. ServerOS clears the copy off it once it’s back.', ['to' => $move->to->name])) : null,
            is_string($dest['error'] ?? null) ? ($applied
                ? self::say(':to couldn’t stop everything the copy started on it: :error Stop it there yourself, or remove the machine.', ['to' => $move->to->name, 'error' => $dest['error']])
                : self::say(':to couldn’t clear the copy off it: :error', ['to' => $move->to->name, 'error' => $dest['error']])) : null,
        ]));
    }

    /** After a rollback, a new machine that was offline stops what the copy brought once it's back. */
    private function stopLeftovers(MachineMove $move, User $user): void
    {
        $clone = self::clone($move);
        $back = $clone['back'] ?? null;
        $dest = $back['dest'] ?? null;
        if ($back === null || $dest === null || ! in_array($dest['state'], ['waiting', 'sent'], true)) {
            return;
        }
        $dest = $this->stopDestination($move, $user, $dest);
        $clone['back'] = ['start' => $back['start'], 'dest' => $dest];
        $values = ['clone' => $clone];
        if ($dest['state'] === 'done') {
            $problems = self::destinationProblems($move, $dest);
            $values['error'] = $problems === [] ? null : implode(' ', $problems);
        }
        $move->forceFill($values)->save();
    }

    /** A cancelled move: the destination deletes the copy and lets go of the key, tried a few times. */
    private function clearUp(MachineMove $move, User $user): void
    {
        $clone = self::clone($move);
        $cleanup = $clone['cleanup'] ?? null;
        if ($cleanup === null || $cleanup['state'] !== 'waiting') {
            return;
        }
        // The receiver or a copy on its way finishes (or is stopped) first, so nothing arrives after.
        $current = $clone['job'] === null ? null : DaemonJob::query()->find($clone['job']);
        if ($current !== null && $current->isActive() && ! $this->overdue($current)) {
            return;
        }
        $job = $cleanup['job'] === null ? null : DaemonJob::query()->find($cleanup['job']);
        if ($job !== null && $job->isActive() && ! $this->overdue($job)) {
            return;
        }
        $tries = $cleanup['tries'];
        if ($job?->state === 'succeeded') {
            $clone['cleanup'] = ['state' => 'done', 'job' => $job->id, 'tries' => $tries];
            $move->forceFill(['clone' => $clone, 'error' => null])->save();

            return;
        }
        if ($job !== null && $job->state !== 'refused') {
            $tries++;
            $error = mb_substr((string) ($job->error['message'] ?? self::say('The job didn’t finish.')), 0, 500);
            $failed = $tries >= self::TRIES;
            $clone['cleanup'] = ['state' => $failed ? 'failed' : 'waiting', 'job' => null, 'tries' => $tries];
            $move->forceFill(['clone' => $clone, 'error' => $failed
                ? self::say(':to couldn’t clear the copy this move sent it: :error Delete /var/lib/serveros/clone on it yourself.', ['to' => $move->to->name, 'error' => $error])
                : null])->save();

            // Sent again on the next tick.
            return;
        }
        if ($this->queue->unavailable($move->to) !== null) {
            return;
        }
        try {
            $sent = $this->send($move->to, $user, 'clone_cleanup', ['type' => 'clone_cleanup', 'public_key' => (string) $move->public_key], self::UNITS_TIMEOUT);
            $clone['cleanup'] = ['state' => 'waiting', 'job' => $sent->id, 'tries' => $tries];
            $move->forceFill(['clone' => $clone])->save();
        } catch (RuntimeException) {
            // Tried again on the next tick.
        }
    }

    private function fail(MachineMove $move, string $error): void
    {
        $move->forceFill(['state' => 'failed', 'error' => mb_substr($error, 0, 2000)])->save();
    }

    /** A job the machine stopped reporting on: past its time, or quiet while the machine is offline. */
    private function overdue(DaemonJob $job): bool
    {
        return $job->created_at?->lt(now()->subSeconds($job->timeoutSecs() + 15 * 60)) === true
            || ($job->isStale() && $this->queue->unavailable($job->machine) !== null);
    }

    /**
     * @param  array<string, mixed>  $job
     *
     * @throws RuntimeException
     */
    private function send(Machine $machine, User $user, string $kind, array $job, int $timeout): DaemonJob
    {
        $record = $this->queue->queue($machine, $user, $kind, $job, null, $timeout);
        $this->queued[] = $record;

        return $record;
    }

    /** The source's records in a connected Cloudflare account point at the address its row has now. */
    private static function repoint(Machine $machine): void
    {
        $id = $machine->id;
        $workspace = $machine->workspace_id;
        DB::afterCommit(function () use ($id, $workspace) {
            if (! app(CloudflareDns::class)->connected($workspace)) {
                return;
            }
            $records = IntegrationDnsRecord::query()->where('machine_id', $id)->get(['service', 'hostname'])->groupBy('service');
            foreach ($records as $service => $rows) {
                PointCloudflareDomains::dispatch($id, (string) $service, array_values($rows->pluck('hostname')->map(fn ($h) => (string) $h)->all()));
            }
        });
    }

    /** Each row's settings go to the daemon it has now, once that daemon is ready for them. */
    private static function resend(Machine ...$machines): void
    {
        $ids = array_map(fn (Machine $m) => $m->id, $machines);
        DB::afterCommit(function () use ($ids) {
            foreach ($ids as $id) {
                ResendMachineSettings::dispatch($id)->delay(now()->addSeconds(5));
            }
        });
    }

    /**
     * What the last copies stopped and disabled on the source, exactly as
     * they said, to enable and start on a rollback.
     *
     * @param  Clone  $clone
     * @return list<string>
     */
    private static function stopped(array $clone): array
    {
        $units = [];
        foreach (DaemonJob::query()->whereKey($clone['finals'])->where('state', 'succeeded')->get() as $job) {
            foreach ((array) ($job->result['stopped'] ?? []) as $unit) {
                if (is_string($unit) && $unit !== '') {
                    $units[] = $unit;
                }
            }
        }

        return array_values(array_unique($units));
    }

    /** @return list<string> "unit: why" for each unit a clone_start couldn't start */
    private static function failedUnits(DaemonJob $job): array
    {
        $failed = [];
        foreach ((array) ($job->result['failed'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['unit'] ?? null)) {
                $failed[] = mb_substr($entry['unit'].(is_string($entry['error'] ?? null) ? ': '.$entry['error'] : ''), 0, 300);
            }
        }

        return $failed;
    }

    /**
     * Machine moves a job on this machine could move on: under way, or
     * ended lately with something left to clear up.
     *
     * @return Collection<int, MachineMove>
     */
    private static function involving(int $machineId): Collection
    {
        return MachineMove::query()->where('mode', 'machine')
            ->where(fn ($q) => $q->where('from_machine_id', $machineId)->orWhere('to_machine_id', $machineId))
            ->where(fn ($q) => $q->whereIn('state', ['copying', 'switching', 'rolling_back'])
                ->orWhere(fn ($q) => $q->whereIn('state', ['cancelled', 'rolled_back'])->where('finished_at', '>=', now()->subDays(self::LEFTOVER_DAYS))))
            ->get();
    }

    /**
     * The move's clone record.
     *
     * @return Clone
     */
    private static function clone(MachineMove $move): array
    {
        return $move->clone ?? ['step' => 'receiver', 'job' => null, 'finals' => [], 'applies' => [], 'swapped' => false];
    }

    private static function lock(MachineMove $move): MachineMove
    {
        return MachineMove::query()->lockForUpdate()->findOrFail($move->id);
    }

    /** @param  array<string, string>  $replace */
    private static function say(string $text, array $replace = []): string
    {
        $line = __($text, $replace);

        return is_string($line) ? $line : $text;
    }
}
