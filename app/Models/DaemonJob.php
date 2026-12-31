<?php

namespace App\Models;

use App\Models\Concerns\CreditsWhoStartedIt;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployFailure;
use App\Support\Files\FileJobs;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/**
 * @property string $id
 * @property int $machine_id
 * @property int|null $user_id
 * @property int|null $impersonation_session_id
 * @property string $kind
 * @property array<string, mixed>|null $command
 * @property string|null $service
 * @property string $state
 * @property string|null $phase
 * @property int|null $progress
 * @property array<int, string>|null $log
 * @property list<array{0: string, 1: int}>|null $phases each step it went through, with when it started (unix ms)
 * @property array<string, mixed>|null $result
 * @property array<string, mixed>|null $error
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $acknowledged_at when the machine first reported on it, even only that it was accepted
 * @property CarbonImmutable|null $dismissed_at when someone marked this failed deploy as done
 * @property int|null $workflow_run_id
 * @property string|null $mcp_call_id
 * @property array{kind: string, job: array<string, mixed>, service: string|null}|null $then
 * @property string|null $workflow_node
 * @property int|null $agent_fix_id
 * @property string|null $trigger
 * @property bool $held
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read User|null $user
 */
class DaemonJob extends Model
{
    use CreditsWhoStartedIt;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    // Holds deploy secrets: never send it to the browser.
    protected $hidden = ['command'];

    public const STALE_AFTER_MINUTES = 10;

    // Kinds that build or switch an app: quiet for a long while is normal
    // there, so they're only stale once their own time is up.
    public const array LONG_KINDS = ['deploy', 'rollback', 'serverless_build'];

    // Copying a whole machine (for hours, with a big file going quietly)
    // and putting the copy in place: also stale only once their own time is
    // up, not after the ten quiet minutes other jobs get.
    public const array QUIET_KINDS = ['clone_send', 'clone_apply'];

    /** Jobs whose output is a console's: shown only to people who see the console. */
    public const array CONSOLE_KINDS = ['service_exec', 'agent_run'];

    /** Jobs whose output only people who manage machines see: a console's, and what the deploy, Docker and disk pages read for them. */
    public const array MANAGE_KINDS = [...self::CONSOLE_KINDS, 'repo_inspect', 'deploy_key', 'resolve_ref', 'docker_resources', 'docker_prune', 'docker_install', 'disk_usage', 'disk_clean'];

    /** Jobs only the person who started them sees the output of, on the page that started them: never in a list of jobs. */
    public const array PRIVATE_KINDS = ['database_query', ...FileJobs::KINDS];

    public const string STOPPED_WAITING = 'Stopped waiting: the daemon never reported back on this job.';

    public const string STOPPED = 'Stopped: ServerOS asked the machine to cancel it.';

    protected function casts(): array
    {
        return [
            'command' => 'encrypted:array',
            'log' => 'array',
            'result' => 'array',
            'error' => 'array',
            'phases' => 'array',
            'then' => 'array',
            'finished_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'held' => 'boolean',
        ];
    }

    // Notes when each step started, so a deploy can be sent on as a trace.
    protected static function booted(): void
    {
        static::saving(function (DaemonJob $job): void {
            if ($job->isDirty('phase') && $job->phase !== null && count($job->phases ?? []) < 40) {
                $job->phases = [...($job->phases ?? []), [$job->phase, (int) now()->valueOf()]];
            }
        });
    }

    public function isActive(): bool
    {
        return in_array($this->state, ['queued', 'running'], true);
    }

    // A held job is waiting in the panel on purpose, so it's never stale. A
    // deploy can go quiet for a long build step, so it's stale only once no
    // word has come for longer than its whole timeout.
    public function isStale(): bool
    {
        if (! $this->isActive() || $this->held || $this->updated_at === null) {
            return false;
        }
        $quiet = in_array($this->kind, [...self::LONG_KINDS, ...self::QUIET_KINDS], true)
            ? max(self::STALE_AFTER_MINUTES * 60, $this->timeoutSecs() + 120)
            : self::STALE_AFTER_MINUTES * 60;

        return $this->updated_at->lt(now()->subSeconds($quiet));
    }

    public function timeoutSecs(): int
    {
        $timeout = $this->command['timeout_secs'] ?? null;

        return is_int($timeout) && $timeout > 0 ? $timeout : 1800;
    }

    /**
     * Whether someone stopped waiting on it in the panel while the machine
     * may still have been working: its last word then is still recorded.
     */
    public function stoppedWaiting(): bool
    {
        $error = is_array($this->error) ? $this->error : [];

        return $this->state === 'cancelled'
            && ($error['phase'] ?? null) === 'panel'
            && (($error['stopped'] ?? false) === true || in_array($error['message'] ?? null, [self::STOPPED_WAITING, self::STOPPED], true));
    }

    public function isRetryable(): bool
    {
        return $this->kind === 'deploy' && $this->command !== null;
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hidesOutput(bool $managesMachines): bool
    {
        return in_array($this->kind, self::PRIVATE_KINDS, true)
            || (! $managesMachines && in_array($this->kind, self::MANAGE_KINDS, true));
    }

    /**
     * The result as the job views may show it: null when it's hidden, and
     * for a repository what it was detected as, never its files.
     *
     * @return array<string, mixed>|null
     */
    public function shownResult(bool $managesMachines): ?array
    {
        if ($this->result === null || $this->hidesOutput($managesMachines)) {
            return null;
        }

        return $this->kind === 'repo_inspect' ? Arr::only($this->result, ['commit', 'detection']) : $this->result;
    }

    /** @return array<string, mixed>|null */
    public function shownError(bool $managesMachines): ?array
    {
        if ($this->error === null || ! $this->hidesOutput($managesMachines)) {
            return $this->error;
        }

        // What went wrong with a query or a file can hold its data or its path.
        return in_array($this->kind, self::PRIVATE_KINDS, true)
            ? ['message' => 'It didn’t work. Only the person who ran it can see why.']
            : Arr::except($this->error, ['output_tail']);
    }

    /**
     * A machine page lists jobs without their logs. A console command keeps
     * its output, because that is the terminal. Opening a job loads its log.
     *
     * @return array<string, mixed>
     */
    public function toPageProps(bool $seesConsole, bool $withLog): array
    {
        $hidden = $this->hidesOutput($seesConsole);
        $removed = AppDeploys::removed($this->machine, $this);

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'service' => $this->service,
            'command' => $this->kind === 'service_exec' && ! $hidden ? ($this->command['job']['command'] ?? null) : null,
            'state' => $this->state,
            'phase' => $this->phase,
            'progress' => $this->progress,
            'source' => in_array($this->kind, self::LONG_KINDS, true) ? AppDeploys::source($this) : null,
            // Where a deploy answers once it's live.
            'url' => $this->kind === 'deploy' ? AppDeploys::url($this) : null,
            'log' => $hidden ? [] : ($withLog ? ($this->log ?? []) : null),
            'result' => $this->shownResult($seesConsole),
            'error' => $this->shownError($seesConsole),
            'explanation' => $hidden ? null : DeployFailure::explain($this),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'retryable' => $this->isRetryable(),
            'stale' => $this->isStale(),
            'removed' => $removed,
            // Whether its app has a page of its own, even when it never ran: where its settings are, and where it's removed.
            'appPage' => $this->kind === 'deploy' && ! $removed && AppDeploys::isApp($this->command['job'] ?? null),
        ];
    }
}
