<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Support\Integrations\IntegrationFailed;
use Throwable;

/**
 * Whether an app runs with the newest version of the secrets its settings
 * point at. A deploy notes each secret's version as it's sent (the
 * secret.read activity entry), a deploy that succeeds makes those the
 * versions the app runs with, and a check every 15 minutes compares them
 * with OpenBao's metadata. Only version numbers are read, never values.
 *
 * What an account's apps run with is kept in its settings under `apps`, by
 * machine and service: `job`, the deploy those came from, `versions`
 * (secret path to version), and `newer`, the secrets that have changed
 * since, each with the newest version seen. Every write to `apps` happens
 * with the account's row locked, reading it again first.
 *
 * @phpstan-type App array{machine: int, service: string, job: string|null, versions: array<string, int>, newer: array<string, int>}
 */
final class SecretRotation
{
    /**
     * A deploy finished. When it succeeded it's what the app runs now: the
     * account it read its secrets from keeps their versions, and every other
     * account forgets the app, as every account does when it read none.
     */
    public static function deployed(DaemonJob $job): void
    {
        $workspace = $job->machine->workspace_id ?? null;
        if ($job->kind !== 'deploy' || $job->state !== 'succeeded' || $job->service === null || $workspace === null) {
            return;
        }
        $accounts = Integration::query()->where('workspace_id', $workspace)->where('provider', 'openbao')->orderBy('id')->get();
        if ($accounts->isEmpty()) {
            return;
        }
        $entry = null;
        $from = null;
        $references = array_filter((array) ($job->command['job']['env'] ?? []), fn (mixed $value) => is_string($value) && str_starts_with($value, SecretReferences::SCHEME));
        if ($references !== []) {
            $read = Activity::query()->where('workspace_id', $workspace)->where('action', 'secret.read')->where('meta->job', $job->id)->latest('id')->first();
            // The read is written once the gateway took the job, so a quick deploy can report before it:
            // DaemonJobQueue::send() calls this again once it's written.
            if ($read === null) {
                return;
            }
            $versions = self::versions($read->meta['versions'] ?? null);
            if ($versions !== []) {
                $from = $read->meta['integration'] ?? null;
                $entry = ['machine' => $job->machine_id, 'service' => $job->service, 'job' => $job->id, 'versions' => $versions, 'newer' => []];
            }
        }
        $key = $job->machine_id.':'.$job->service;
        foreach ($accounts as $account) {
            $id = $account->id;
            // Every account, with its row locked and read again: one that looked as if it had nothing to forget
            // may get an older deploy's entry written any moment, and only this lock orders that write and this one.
            self::change($id, function (array $apps) use ($id, $from, $entry, $key, $job): array {
                // Under the lock: a deploy or rollback of the app that finished after this one owns the entry, and this
                // deploy's own entry, written already, may hold changes a check saw since.
                if (self::superseded($job) || ($apps[$key]['job'] ?? null) === $job->id) {
                    return $apps;
                }
                if ($entry !== null && $id === $from) {
                    $apps[$key] = $entry;
                } else {
                    unset($apps[$key]);
                }

                return $apps;
            });
        }
    }

    /** Whether a deploy or rollback of the same app finished after $job, so what's live isn't $job any more. */
    private static function superseded(DaemonJob $job): bool
    {
        return DaemonJob::query()->where('machine_id', $job->machine_id)->where('service', $job->service)->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')->whereKeyNot($job->id)->where('finished_at', '>', $job->fromDateTime($job->finished_at ?? now()))->exists();
    }

    /**
     * Compares what an account's apps run with to OpenBao now, and says so
     * in the activity log each time a secret's version grows past the one
     * last seen.
     *
     * @return int how many apps have a newer secret waiting
     *
     * @throws IntegrationFailed when OpenBao can't be signed in to
     */
    public static function check(Integration $integration): int
    {
        $apps = self::apps($integration);
        if ($apps === []) {
            return 0;
        }
        $mount = (string) ($integration->meta['mount'] ?? '');
        $now = [];
        // An account still saved at an http:// address can't be signed in to until it's moved to https: nothing is
        // asked, so its secrets stay as they were instead of the check failing every time.
        if (! OpenBaoProvider::plainHttp($integration)) {
            [$client, $signedIn] = SecretReferences::signIn($integration);
            try {
                foreach ($apps as $app) {
                    foreach (array_keys($app['versions']) as $path) {
                        if (! array_key_exists($path, $now)) {
                            $version = SecretReferences::metadataOf($client, $mount, $path)['version'] ?? 0;
                            $now[$path] = $version > 0 ? $version : null;
                        }
                    }
                }
            } finally {
                if ($signedIn) {
                    $client->revokeSelf();
                }
            }
        }

        // What's kept now, not what was read before asking OpenBao: a deploy that finished meanwhile stays.
        $changed = [];
        $waiting = 0;
        self::change($integration->id, function (array $apps) use ($integration, $now, &$changed, &$waiting): array {
            foreach ($apps as $key => $app) {
                $machine = Machine::query()->where('workspace_id', $integration->workspace_id)->find($app['machine']);
                if ($machine === null) {
                    unset($apps[$key]);

                    continue;
                }
                $grown = [];
                foreach ($app['versions'] as $path => $version) {
                    // A secret not asked about, or whose version isn't known, stays as it was.
                    $current = $now[$path] ?? null;
                    if ($current === null) {
                        continue;
                    }
                    if ($current <= $version) {
                        unset($app['newer'][$path]);
                    } elseif ($current !== ($app['newer'][$path] ?? null)) {
                        if ($current > ($app['newer'][$path] ?? $version)) {
                            $grown[] = $path;
                        }
                        $app['newer'][$path] = $current;
                    }
                }
                $apps[$key] = $app;
                if ($grown !== []) {
                    $changed[] = [$machine, $app, $grown];
                }
                $waiting += $app['newer'] === [] ? 0 : 1;
            }

            return $apps;
        });

        // `newer` is kept already, so a change one app can't say is reported, never left to stop the others'.
        foreach ($changed as [$machine, $app, $grown]) {
            try {
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $grown]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $waiting;
    }

    /**
     * The apps with a newer secret waiting, for the account's page.
     *
     * @return list<array{service: string, machine: string, secrets: list<string>}>
     */
    public static function waiting(Integration $integration): array
    {
        $out = [];
        foreach (self::apps($integration) as $app) {
            if ($app['newer'] !== []) {
                $out[] = ['service' => $app['service'], 'machine' => (string) (Machine::query()->find($app['machine'])->name ?? ''), 'secrets' => array_keys($app['newer'])];
            }
        }

        return $out;
    }

    /**
     * Changes an account's `apps` with its row locked, from what's kept at
     * that moment, so two writers never undo each other.
     *
     * @param  callable(array<string, App>): array<string, App>  $change
     */
    private static function change(int $id, callable $change): void
    {
        Integration::changeSettings($id, function (Integration $integration) use ($change): array {
            $apps = self::apps($integration);
            $changed = $change($apps);

            return $changed === $apps ? ($integration->settings ?? []) : [...($integration->settings ?? []), 'apps' => $changed];
        });
    }

    /** @return array<string, App> */
    private static function apps(Integration $integration): array
    {
        $out = [];
        foreach ((array) $integration->setting('apps', []) as $key => $app) {
            if (is_array($app) && is_int($app['machine'] ?? null) && is_string($app['service'] ?? null)) {
                $out[(string) $key] = [
                    'machine' => $app['machine'],
                    'service' => $app['service'],
                    'job' => is_string($app['job'] ?? null) ? $app['job'] : null,
                    'versions' => self::versions($app['versions'] ?? null),
                    'newer' => self::versions($app['newer'] ?? null),
                ];
            }
        }

        return $out;
    }

    /** @return array<string, int> secret path to version, from whatever was kept */
    private static function versions(mixed $kept): array
    {
        $out = [];
        foreach (is_array($kept) ? $kept : [] as $path => $version) {
            if (is_int($version)) {
                $out[(string) $path] = $version;
            }
        }

        return $out;
    }
}
