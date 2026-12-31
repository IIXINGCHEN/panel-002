<?php

namespace App\Support\Machines;

use App\Models\DaemonJob;
use App\Support\DaemonGatewayClient;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Jobs a machine hasn't said anything about for a while, though it's
 * connected. What it said may have been lost on the way: a machine sends a
 * job's outcome once, and the gateway drops reports when the panel can't
 * keep up. The machine keeps how each job went, so it's asked.
 */
final class QuietJobs
{
    private const int QUIET_MINUTES = 3;

    public function __construct(private readonly DaemonGatewayClient $gateway) {}

    /** @return int how many were asked about */
    public function ask(): int
    {
        if (! config('daemon.commands_enabled')) {
            return 0;
        }

        $asked = 0;
        // A day back: a machine keeps them for 30, and nothing is still waited on after that long.
        $jobs = DaemonJob::query()->with('machine')->whereIn('state', ['queued', 'running'])->where('held', false)
            ->where('created_at', '>', now()->subDay())->where('updated_at', '<', now()->subMinutes(self::QUIET_MINUTES))
            ->whereHas('machine', fn ($query) => $query->whereNotNull('uid')->whereNull('disconnected_at')->where('last_seen_at', '>', now()->subMinutes(2)))
            ->oldest('updated_at')->limit(200)->get();
        foreach ($jobs as $job) {
            if (! Cache::add(self::key($job->id), true, self::QUIET_MINUTES * 60)) {
                continue;
            }
            try {
                $asked += $this->gateway->ask($job->machine, $job->id) ? 1 : 0;
            } catch (RuntimeException) {
                // The gateway itself is away: the rest would only wait for it too.
                break;
            }
        }

        return $asked;
    }

    /**
     * What to record when a machine takes a job it was asked about as a new
     * one: it had no record of it. Null when it wasn't asked.
     *
     * @return array{phase: string, message: string}|null
     */
    public static function unknown(DaemonJob $job): ?array
    {
        if (! Cache::has(self::key($job->id))) {
            return null;
        }

        return ['phase' => 'panel', 'message' => $job->acknowledged_at === null
            ? 'The machine never got this job, so nothing was changed. Try it again.'
            : 'The machine has no record of this job any more, so it isn’t known how it went.'];
    }

    private static function key(string $job): string
    {
        return 'quiet-job:'.$job;
    }
}
