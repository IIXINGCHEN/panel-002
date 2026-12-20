<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Support\Integrations\IntegrationFailed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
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
 * (secret path to version), `created` (when each secret was made, which
 * tells a secret deleted and made again from the one deployed), `newer`,
 * the secrets that have changed since, each with the newest version seen,
 * and `gone`, the secrets whose newest version can't be read, each with
 * that version and why (deleted, destroyed, or missing: no such secret any
 * more, version 0). Every write to `apps` happens with the account's row
 * locked, reading it again first.
 *
 * @phpstan-type Gone array{version: int, reason: string|null}
 * @phpstan-type App array{machine: int, service: string, job: string|null, versions: array<string, int>, created?: array<string, string>, newer: array<string, int>, gone?: array<string, Gone>}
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
                $created = self::created($read->meta['created'] ?? null);
                $entry = ['machine' => $job->machine_id, 'service' => $job->service, 'job' => $job->id, 'versions' => $versions, ...($created === [] ? [] : ['created' => $created]), 'newer' => []];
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

    /**
     * Whether $metadata is older than what's kept for $path: a secret made
     * before the one kept, or a lower version of the same one. No secret
     * at all (version 0) is never older.
     *
     * @param  array{version: int, created: string|null, readable: bool, destroyed: bool}  $metadata
     * @param  App  $app
     */
    private static function stale(array $metadata, array $app, string $path): bool
    {
        $kept = $app['created'][$path] ?? null;
        if ($metadata['version'] === 0) {
            return false;
        }
        if ($kept !== null && $metadata['created'] !== null && ($order = self::madeOrder($metadata['created'], $kept)) !== 0) {
            return $order < 0;
        }

        return $metadata['version'] < max($app['versions'][$path] ?? 0, $app['newer'][$path] ?? 0, $app['gone'][$path]['version'] ?? 0);
    }

    /**
     * How two creation times compare (below 0 when $a is earlier, 0 when
     * they're the same moment), as times: OpenBao can write the same moment
     * with another offset or number of fractional digits. As text only when
     * one isn't a time at all.
     */
    private static function madeOrder(string $a, string $b): int
    {
        try {
            return CarbonImmutable::parse($a) <=> CarbonImmutable::parse($b);
        } catch (Throwable) {
            return strcmp($a, $b);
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
        // Which deploy each app ran when OpenBao was asked: one deployed again meanwhile is compared next time.
        $sampled = array_map(fn (array $app) => $app['job'], $apps);
        $asked = microtime(true);
        $now = [];
        // An account still saved at an http:// address can't be signed in to until it's moved to https: nothing is
        // asked, so its secrets stay as they were and are said below as unchecked, instead of the check failing every time.
        $http = OpenBaoProvider::plainHttp($integration);
        if (! $http) {
            [$client, $signedIn] = SecretReferences::signIn($integration);
            try {
                foreach ($apps as $app) {
                    foreach (array_keys($app['versions']) as $path) {
                        if (! array_key_exists($path, $now)) {
                            $now[$path] = SecretReferences::metadataOf($client, $mount, $path);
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
        $unreadable = [];
        $unknown = [];
        $waiting = 0;
        $applied = false;
        // Applied only if no check that started later has been applied already (a manual secrets:check next to the
        // scheduled one). That orders checks by their start, not by when each secret was read: one that started later but
        // read a secret earlier can still put back an older state for it until the next check. It only drives notices.
        $twice = [];
        self::change($integration->id, function (array $apps) use ($integration, $now, $sampled, &$changed, &$unreadable, &$unknown, &$waiting, &$applied, &$twice): array {
            $applied = true;
            foreach ($apps as $key => $app) {
                $machine = Machine::query()->where('workspace_id', $integration->workspace_id)->find($app['machine']);
                if ($machine === null) {
                    unset($apps[$key]);

                    continue;
                }
                if (! array_key_exists($key, $sampled) || $sampled[$key] !== $app['job']) {
                    $waiting += $app['newer'] === [] ? 0 : 1;

                    continue;
                }
                $grown = [];
                /** @var array<string, list<string>> $gone */
                $gone = [];
                foreach ($app['versions'] as $path => $version) {
                    // A secret whose metadata can't be read (403, or no answer) stays as it was, and is said below.
                    $metadata = $now[$path] ?? null;
                    if ($metadata === null) {
                        $unknown[$path] = true;

                        continue;
                    }
                    // Two checks at once: an older look applied after a newer one changes nothing.
                    if (self::stale($metadata, $app, $path)) {
                        continue;
                    }
                    // Deleted and made again: none of its versions is the one deployed, so any is newer.
                    if (isset($app['created'][$path], $metadata['created']) && self::madeOrder($metadata['created'], $app['created'][$path]) !== 0) {
                        [$app['versions'][$path], $app['created'][$path], $version] = [0, $metadata['created'], 0];
                        unset($app['newer'][$path]);
                    }
                    $current = $metadata['version'];
                    // Its newest version can't be read: said once for each version and why (deleted, then destroyed, is
                    // said twice), and deploying again would fail until one can. One kept before the why was (no reason)
                    // was said already, so it only takes the why.
                    if (! $metadata['readable']) {
                        unset($app['newer'][$path]);
                        $reason = $current === 0 ? 'missing' : ($metadata['destroyed'] ? 'destroyed' : 'deleted');
                        $kept = $app['gone'][$path] ?? null;
                        if ($kept === null || $kept['version'] !== $current || ($kept['reason'] !== null && $kept['reason'] !== $reason)) {
                            $gone[$reason][] = $path;
                        }
                        $app['gone'][$path] = ['version' => $current, 'reason' => $reason];

                        continue;
                    }
                    unset($app['gone'][$path]);
                    if ($current <= $version) {
                        unset($app['newer'][$path]);
                    } elseif ($current !== ($app['newer'][$path] ?? null)) {
                        if ($current > ($app['newer'][$path] ?? $version)) {
                            $grown[] = $path;
                        }
                        $app['newer'][$path] = $current;
                    }
                }
                if (($app['gone'] ?? []) === []) {
                    unset($app['gone']);
                }
                $apps[$key] = $app;
                if ($grown !== []) {
                    $changed[] = [$machine, $app, $grown];
                }
                if ($gone !== []) {
                    $unreadable[] = [$machine, $app, $gone];
                }
                $waiting += $app['newer'] === [] ? 0 : 1;
            }
            // The secrets this check missed, kept here so a check that started later and read them (an empty list)
            // isn't undone by this one: under the account's lock, and only when this check is applied.
            $missed = 'openbao:missed:'.$integration->id;
            $before = Cache::get($missed);
            $twice = array_values(array_filter(array_keys($unknown), fn (string $path) => in_array($path, is_array($before) ? $before : [], true)));
            Cache::put($missed, array_keys($unknown), now()->addWeek());

            return $apps;
        }, $asked);
        // A check that started later was applied first: this one changed nothing, so it counts what that one kept.
        if (! $applied) {
            $kept = Integration::query()->find($integration->id);
            $waiting = $kept === null ? 0 : count(self::waiting($kept));
        }

        // `newer` is kept already, so a change one app can't say is reported, never left to stop the others'.
        foreach ($changed as [$machine, $app, $grown]) {
            try {
                Activity::system($integration->workspace_id, 'secret.changed', $app['service'], $machine, ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $grown]);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // One entry for each reason (deleted, destroyed, or no such secret: missing), so each says what happened.
        foreach ($unreadable as [$machine, $app, $gone]) {
            foreach ($gone as $reason => $paths) {
                try {
                    Activity::system($integration->workspace_id, 'secret.unreadable', $app['service'], $machine, ['integration' => $integration->id, 'account' => $integration->label, 'secrets' => $paths, 'reason' => $reason]);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
        // Secrets deployed apps read that can't be checked any more (lost read on their metadata, OpenBao didn't
        // answer, or an http address): changes to them go unnoticed, so it's said, once a day per account. Only
        // for a secret this check and the one before both missed, so one slow answer says nothing; a read resets it.
        // A write that fails gives the day's slot back, so the next check says it. A check that one started later
        // was applied before misses nothing ($twice stays empty): that one's list is kept.
        $slot = 'openbao:unchecked:'.$integration->id;
        if ($twice !== [] && Cache::add($slot, true, now()->addDay())) {
            $said = null;
            try {
                $said = Activity::system($integration->workspace_id, 'secret.unchecked', $integration->label, null, ['integration' => $integration->id, 'secrets' => $twice, ...($http ? ['http' => true] : [])]);
            } catch (Throwable $e) {
                report($e);
            }
            if ($said === null) {
                Cache::forget($slot);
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
     * What the app's page says about its secrets: the ones newer in OpenBao
     * than it was deployed with, and the ones that can't be read there any
     * more. Only when what's kept is for $live, the job that's live, since
     * after a rollback or a newer deploy it's about another release. Null
     * for an app with no setting that points at OpenBao.
     *
     * @param  array<array-key, mixed>  $env  the live deploy's settings
     * @return array{newer: list<string>, gone: list<string>, account: string|null}|null
     */
    public static function forApp(Machine $machine, string $service, array $env, ?string $live = null): ?array
    {
        try {
            if (SecretReferences::in($env) === []) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }
        $newer = [];
        $gone = [];
        $account = null;
        $accounts = Integration::query()->where('workspace_id', $machine->workspace_id)->where('provider', 'openbao')->orderBy('id')->get();
        foreach ($accounts as $integration) {
            $app = self::apps($integration)[$machine->id.':'.$service] ?? null;
            if ($app !== null) {
                $account = $integration->label;
                if ($live === null || $app['job'] === $live) {
                    [$newer, $gone] = [array_keys($app['newer']), array_keys($app['gone'] ?? [])];
                }
            }
        }

        return ['newer' => $newer, 'gone' => $gone, 'account' => $account];
    }

    /**
     * Changes an account's `apps` with its row locked, from what's kept at
     * that moment, so two writers never undo each other.
     *
     * With $asked, when a check started asking OpenBao, it changes nothing
     * if a check that started later was applied already (kept as `checked`,
     * by the clock of the machine that ran it). That's start order, not the
     * order each secret was read in.
     *
     * @param  callable(array<string, App>): array<string, App>  $change
     */
    private static function change(int $id, callable $change, ?float $asked = null): void
    {
        Integration::changeSettings($id, function (Integration $integration) use ($change, $asked): array {
            $settings = $integration->settings ?? [];
            $checked = $settings['checked'] ?? null;
            if ($asked !== null && is_numeric($checked) && (float) $checked > $asked) {
                return $settings;
            }
            $apps = self::apps($integration);
            $changed = $change($apps);

            return [...$settings, ...($changed === $apps ? [] : ['apps' => $changed]), ...($asked === null ? [] : ['checked' => $asked])];
        });
    }

    /** @return array<string, App> */
    private static function apps(Integration $integration): array
    {
        $out = [];
        foreach ((array) $integration->setting('apps', []) as $key => $app) {
            if (is_array($app) && is_int($app['machine'] ?? null) && is_string($app['service'] ?? null)) {
                // created and gone only when there are any, as a deploy keeps them.
                $out[(string) $key] = array_filter([
                    'machine' => $app['machine'],
                    'service' => $app['service'],
                    'job' => is_string($app['job'] ?? null) ? $app['job'] : null,
                    'versions' => self::versions($app['versions'] ?? null),
                    'created' => self::created($app['created'] ?? null),
                    'newer' => self::versions($app['newer'] ?? null),
                    'gone' => self::gone($app['gone'] ?? null),
                ], fn (mixed $value, string $field) => ! in_array($field, ['created', 'gone'], true) || $value !== [], ARRAY_FILTER_USE_BOTH);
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

    /**
     * Secret path to the version that can't be read and why, from whatever
     * was kept. One kept as only its version, before the why was, has no
     * reason.
     *
     * @return array<string, array{version: int, reason: string|null}>
     */
    private static function gone(mixed $kept): array
    {
        $out = [];
        foreach (is_array($kept) ? $kept : [] as $path => $gone) {
            if (is_int($gone)) {
                $out[(string) $path] = ['version' => $gone, 'reason' => null];
            } elseif (is_array($gone) && is_int($gone['version'] ?? null)) {
                $out[(string) $path] = ['version' => $gone['version'], 'reason' => is_string($gone['reason'] ?? null) ? $gone['reason'] : null];
            }
        }

        return $out;
    }

    /** @return array<string, string> secret path to when it was made, from whatever was kept */
    private static function created(mixed $kept): array
    {
        return array_filter(is_array($kept) ? array_map(fn (mixed $time) => is_string($time) ? $time : '', $kept) : [], fn (string $time) => $time !== '');
    }
}
