<?php

namespace App\Support\Otel;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Projects\Placement;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * Keeps the collector on each machine that has one in step with where the
 * workspace sends things: it's sent out again when a destination, a machine's
 * tags or what it's called changes, and not otherwise.
 */
final class Collectors
{
    public const string SERVICE = 'serveros-telemetry';

    /** The oldest kernel the tracer runs on. */
    public const string TRACER_KERNEL = '5.8';

    private const int DEPLOY_SECONDS = 900;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Turns app traces on for a machine, or changes whether it has the tracer.
     *
     * @throws RuntimeException when the job can't go to the machine
     */
    public function turnOn(Machine $machine, User $user, bool $tracer): OtelCollector
    {
        if (($why = self::refusal($machine, $tracer)) !== null) {
            throw new RuntimeException($why);
        }
        $collector = $machine->otelCollector()->first() ?? new OtelCollector;
        if (! $collector->exists) {
            $collector->forceFill(['workspace_id' => $machine->workspace_id, 'machine_id' => $machine->id]);
        }
        $collector->forceFill(['user_id' => $user->id, 'tracer' => $tracer, 'error' => null])->save();
        $this->deploy($collector, $machine, $user);

        return $collector;
    }

    /** @throws RuntimeException when the job can't go to the machine */
    public function turnOff(OtelCollector $collector, User $user): void
    {
        $machine = $collector->machine;
        $containers = Placement::containers($machine, self::SERVICE);
        // A machine that's gone from here, or never got it, has nothing to remove.
        if ($containers !== [] && $machine->uid !== null) {
            if (($why = $this->queue->unavailable($machine, 'service_remove')) !== null) {
                throw new RuntimeException($why);
            }
            // Removing one container of a Compose app takes the rest with it.
            $key = (string) $containers[0]['key'];
            $this->queue->queue($machine, $user, 'service_remove', ['type' => 'service_remove', 'service' => $key, 'delete_data' => true, 'delete_adopted_volumes' => false], $key, audit: false);
        } elseif ($collector->job?->isActive() === true || ($collector->job?->state === 'succeeded' && $collector->job->finished_at?->gt(now()->subMinutes(5)))) {
            throw new RuntimeException(Otlp::t('The collector is still being set up on :machine. Try again in a minute.', ['machine' => $machine->name]));
        }
        $collector->delete();
    }

    /** Why this machine can't have it, in words for the person turning it on. */
    public static function refusal(Machine $machine, bool $tracer): ?string
    {
        if ($machine->hasDocker() === false) {
            return Otlp::t(':machine has no Docker, which the collector runs in.', ['machine' => $machine->name]);
        }
        if ($tracer && ! self::canTrace($machine)) {
            return Otlp::t(':machine’s Linux is too old to trace apps from outside: that needs kernel :version or newer.', ['machine' => $machine->name, 'version' => self::TRACER_KERNEL]);
        }

        return null;
    }

    public static function canTrace(Machine $machine): bool
    {
        $kernel = $machine->facts['kernel'] ?? null;

        return is_string($kernel) && preg_match('/^\d+\.\d+/', $kernel, $m) === 1 && version_compare($m[0], self::TRACER_KERNEL, '>=');
    }

    /** Whether the machine has anything the tracer looks at: a container of an app's, or an app server outside Docker. */
    public static function hasApps(Machine $machine): bool
    {
        if ($machine->inventory === null) {
            return true;
        }
        foreach ($machine->inventory['services'] ?? [] as $service) {
            $name = is_array($service) && is_string($service['name'] ?? null) ? $service['name'] : '';
            if (str_starts_with($name, 'serveros-'.self::SERVICE)) {
                continue;
            }
            $key = is_array($service) && is_string($service['key'] ?? null) ? $service['key'] : '';
            if (str_starts_with($key, 'docker:') || preg_match('/^(php|node|bun|deno|python|ruby|java|dotnet)/i', $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Sends out every collector of the workspace whose settings changed. */
    public function sync(Workspace $workspace): int
    {
        $sent = 0;
        foreach ($workspace->otelCollectors()->with(['machine.tags', 'workspace.owner', 'user', 'job'])->get() as $collector) {
            $sent += $this->bringUpToDate($collector) ? 1 : 0;
        }

        return $sent;
    }

    /** Sends the collector out again if what it should be isn't what it went out as. */
    public function bringUpToDate(OtelCollector $collector): bool
    {
        $machine = $collector->machine;
        $user = $collector->user ?? $collector->workspace->owner;
        $job = $collector->job;
        if ($user === null || ($job !== null && $job->isActive() && ! $job->isStale())
            || CollectorConfig::job($collector, $machine, self::destinations($machine))['commit'] === $collector->deployed_hash
            || $this->queue->unavailable($machine, 'deploy') !== null) {
            return false;
        }
        try {
            $this->deploy($collector, $machine, $user);
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /** @return Collection<int, OtelDestination> what a machine's collector sends to */
    public static function destinations(Machine $machine): Collection
    {
        return OtelDestination::query()->where('workspace_id', $machine->workspace_id)->where('paused', false)->orderBy('id')->get()
            ->filter(fn (OtelDestination $destination) => $destination->covers($machine))->values();
    }

    /** Called when a job on it finishes: one that failed is sent again only when someone asks, or something changes. */
    public static function jobFinished(DaemonJob $job): void
    {
        // Removed from the machine's own services list: it's off here too.
        if ($job->kind === 'service_remove' && $job->state === 'succeeded') {
            if (in_array($job->service, array_column(Placement::containers($job->machine, self::SERVICE), 'key'), true)) {
                OtelCollector::query()->where('machine_id', $job->machine_id)->where('created_at', '<', $job->created_at)->delete();
            }

            return;
        }
        if ($job->kind === 'deploy' && $job->service === self::SERVICE) {
            OtelCollector::query()->where('job_id', $job->id)->update(['error' => $job->state === 'succeeded' ? null
                : mb_substr((string) ($job->error['message'] ?? Otlp::t('The collector didn’t start. Its job says why.')), 0, 500)]);
        }
    }

    /** @throws RuntimeException */
    private function deploy(OtelCollector $collector, Machine $machine, User $user): void
    {
        $spec = CollectorConfig::job($collector, $machine, self::destinations($machine));
        try {
            if (($why = $this->queue->unavailable($machine, 'deploy')) !== null) {
                throw new RuntimeException($why);
            }
            $job = $this->queue->queue($machine, $user, 'deploy', $spec, self::SERVICE, self::DEPLOY_SECONDS, trigger: 'telemetry', audit: false);
        } catch (RuntimeException $e) {
            $collector->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();

            throw $e;
        }
        $collector->forceFill(['job_id' => $job->id, 'deployed_hash' => $spec['commit'], 'error' => null])->save();
    }
}
