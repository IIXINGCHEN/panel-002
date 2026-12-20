<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Deploys\BuildSettings;
use App\Support\Integrations\IntegrationFailed;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Settings that point at a secret in the workspace's OpenBao instead of
 * holding a value: `bao://secret/shop#DB_PASSWORD` is the key DB_PASSWORD of
 * the secret shop in the mount secret.
 *
 * ServerOS never reads the value. As a deploy is sent, each secret is asked
 * for wrapped (OpenBaoClient::wrapped), which gives a single-use token, and
 * the machine's daemon unwraps it. Only the reference is ever stored.
 */
final class SecretReferences
{
    public const string SCHEME = 'bao://';

    /**
     * How long a machine has to unwrap a token, in seconds: it does so as
     * the deploy starts, and one that waited longer fails there, to be
     * deployed again for fresh tokens.
     */
    public const int WRAP_TTL = 180;

    /**
     * The daemon's event for a token OpenBao turned down while it still had
     * time left: it may already have been used. Neither OpenBao's answer nor
     * the clock can prove it was.
     */
    public const string TOKEN_USED = 'secret_token_used';

    /** The daemon's event for a token made for another path, or by sys/wrapping/wrap: it stopped the deploy without unwrapping it. */
    public const string TOKEN_MISMATCH = 'secret_token_mismatch';

    /** The daemon's event for any other token OpenBao turned down: it may have run out, been revoked or been used. */
    public const string TOKEN_INVALID = 'secret_token_invalid';

    /** How long, in seconds, the same app on the same machine gets no second entry for one of those events. */
    public const int TOKEN_USED_QUIET = 300;

    /** How many apps the panel can't name (no deploy of theirs there lately) get an entry per machine in that time. */
    public const int TOKEN_USED_UNNAMED = 5;

    /** Why a daemon says a token wasn't made for its path: made for another one, or by sys/wrapping/wrap. */
    private const array MISMATCH_REASONS = ['other_path', 'wrap_route'];

    // \z, not $: $ also matches before a newline at the end, which the daemon would refuse.
    private const string PATH = '/^[A-Za-z0-9][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9][A-Za-z0-9_.-]*)+\z/';

    // As long as the daemon takes (valid_key): a longer one is refused here, before anything is sent.
    private const string KEY = '/^[A-Za-z0-9_.-]{1,128}\z/';

    // The daemon takes a wrap's path up to 512 characters (deploy_secrets_path). That is the
    // API path, which on a version 2 mount can have data/ added, so a reference's path has 5 less.
    public const int MAX_PATH = 507;

    /** What a reference pasted with something around it has there: spaces, line breaks, quotes. */
    private const string AROUND = " \t\n\r\0\x0B\"'`";

    /** How many allowed paths an account can have. */
    public const int MAX_PATHS = 50;

    // An allowed path: like a reference's, and may be only the mount.
    private const string PREFIX = '/^[A-Za-z0-9][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9][A-Za-z0-9_.-]*)*\z/';

    /**
     * The settings in $env that are references, by name.
     *
     * @param  array<array-key, mixed>  $env
     * @return array<string, array{path: string, key: string}>
     *
     * @throws RuntimeException when one starts with bao:// and isn't a reference, or is one with spaces or quotes around it
     */
    public static function in(array $env): array
    {
        $found = [];
        foreach ($env as $name => $value) {
            self::refusePadded($name, $value);
            if (! is_string($value) || ! str_starts_with($value, self::SCHEME)) {
                continue;
            }
            [$path, $key] = array_pad(explode('#', substr($value, strlen(self::SCHEME)), 2), 2, '');
            $path = trim($path, '/');
            if (preg_match(self::PATH, $path) !== 1 || preg_match(self::KEY, $key) !== 1) {
                throw new RuntimeException(self::say(':name isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.', ['name' => (string) $name]));
            }
            if (strlen($path) > self::MAX_PATH) {
                throw new RuntimeException(self::say(':name points at a secret path longer than :max characters, which machines can’t take. Use a shorter path.', ['name' => (string) $name, 'max' => (string) self::MAX_PATH]));
            }
            $found[(string) $name] = ['path' => $path, 'key' => $key];
        }

        return $found;
    }

    /**
     * Whether $value is a setting that points at a secret, as a deploy
     * reads it: one that starts with bao://. What it points at is only
     * fetched by the machine, so the panel has the reference, never the
     * value, and anything that would use the value here has to leave it
     * out or say it can't.
     */
    public static function isReference(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::SCHEME);
    }

    /**
     * Whether the workspace has an OpenBao connected. Without one a deploy
     * doesn't look for references at all: a value that starts with bao://
     * is then a plain value, sent as it is.
     */
    public static function usedBy(Workspace $workspace): bool
    {
        return $workspace->integrations()->where('provider', 'openbao')->exists();
    }

    /**
     * A reference pasted with a space, a line break or quotes around it would
     * otherwise reach the container as that text, so it's refused, saying
     * what to take out. Trimming it here instead would deploy something other
     * than what the setting says.
     *
     * @throws RuntimeException
     */
    private static function refusePadded(int|string $name, mixed $value): void
    {
        if (! is_string($value)) {
            return;
        }
        $trimmed = trim($value, self::AROUND);
        if ($trimmed !== $value && str_starts_with($trimmed, self::SCHEME)) {
            throw new RuntimeException(self::say(':name has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.', ['name' => (string) $name]));
        }
    }

    /**
     * A deploy job with no reference in what its build is given: OpenBao
     * settings are for the running app only, since the machine fills `env`
     * from OpenBao and nothing else. A setting that holds one leaves the
     * build arguments and the build's env file, where it would only be the
     * bao:// text. One that is only for the build is refused instead of
     * being dropped without a word.
     *
     * @param  array<array-key, mixed>  $job
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException in words for the person deploying
     */
    public static function outOfBuild(array $job): array
    {
        $isReference = self::isReference(...);
        $env = (array) ($job['env'] ?? []);
        if (is_array($job['build'] ?? null) && isset($job['build']['args'])) {
            $args = (array) $job['build']['args'];
            foreach ($args as $name => $value) {
                self::refusePadded($name, $value);
            }
            $references = array_filter($args, $isReference);
            foreach (array_keys($references) as $name) {
                if (! $isReference($env[$name] ?? null)) {
                    throw new RuntimeException(self::say(':name points at a secret in OpenBao, and only the running app gets those, not its build. Tick Runtime for it, or give the build a plain value.', ['name' => (string) $name]));
                }
            }
            if ($references !== []) {
                // Kept even when empty, as BuildSettings leaves it: no args list reads as a build from before build settings.
                $job['build']['args'] = (object) array_diff_key($args, $references);
            }
        }
        $files = is_object($job['files'] ?? null) ? (array) $job['files'] : (is_array($job['files'] ?? null) ? $job['files'] : null);
        $file = BuildSettings::BUILD_ENV_FILE;
        if ($files !== null && is_string($files[$file] ?? null)) {
            $all = array_filter(explode("\n", $files[$file]), fn (string $line) => trim($line) !== '');
            $lines = array_filter($all, function (string $line) use ($isReference): bool {
                [, $value] = [...explode('=', $line, 2), ''];

                return ! $isReference(trim($value, '"'));
            });
            if ($lines === $all) {
                return $job;
            }
            if ($lines === []) {
                unset($files[$file]);
            } else {
                $files[$file] = implode("\n", $lines)."\n";
            }
            $job['files'] = (object) $files;
        }

        return $job;
    }

    /**
     * $env without its references, and what the daemon needs to fetch them:
     * the deploy job's `secrets`, or null when there are none.
     *
     * @param  array<array-key, mixed>  $env
     * @return array{env: array<array-key, mixed>, secrets: array<string, mixed>|null, read?: array{integration: int, account: string, secrets: list<string>, settings: list<string>, versions: array<string, int|null>, created: array<string, string>}}
     *
     * `read` says what was asked for, for the activity log: the account, the
     * secrets' paths, the settings' names and, on a version 2 mount, each
     * secret's version at that moment and when the secret was made. Never a
     * value or a token.
     *
     * $withPath gives each token the API path it was made by reading, for a
     * daemon that checks it with OpenBao before unwrapping (its hello says
     * deploy_secrets_path).
     *
     * @throws RuntimeException in words for the person deploying
     */
    public function forDeploy(Workspace $workspace, array $env, bool $withPath = false): array
    {
        $references = self::in($env);
        if ($references === []) {
            return ['env' => $env, 'secrets' => null];
        }
        $integration = $this->account($workspace, $references);
        // Before anything is asked of OpenBao: a setting saved before the list was narrowed is caught here.
        foreach ($references as $name => $reference) {
            if (! self::allows($integration, $reference['path'])) {
                throw new RuntimeException(self::outside($integration, $name, $reference['path']));
            }
        }
        $meta = $integration->meta ?? [];
        $address = (string) ($meta['address'] ?? $integration->credential('url'));
        if (preg_match('#^https://[A-Za-z0-9.\-\[\]:]+\z#', $address) !== 1) {
            throw new RuntimeException(self::say('Machines fetch secrets from OpenBao over https at its own address, and :address isn’t one. Connect it at an address like https://bao.example.com:8200.', ['address' => $address]));
        }
        $mount = (string) ($meta['mount'] ?? '');
        $kv = (int) ($meta['kv'] ?? 2) === 1 ? 1 : 2;
        $namespace = is_string($meta['namespace'] ?? null) && $meta['namespace'] !== '' ? $meta['namespace'] : null;

        // One token per secret, however many of its keys are used.
        $bySecret = [];
        foreach ($references as $name => $reference) {
            $bySecret[self::apiPath($mount, $kv, $reference['path'])][$name] = $reference['key'];
        }

        $wraps = [];
        $versions = [];
        $created = [];
        try {
            // Asked once, briefly, and all within OpenBaoClient::DEADLINE: the person deploying is waiting on this.
            [$client, $signedIn] = self::signIn($integration, quick: true);
            try {
                foreach ($bySecret as $path => $settings) {
                    // The version first, then the read pinned to it (?version=N), so the version noted is the one
                    // the machine gets. The query isn't part of the path OpenBao gives as creation_path.
                    $metadata = $kv === 2 ? self::metadataOf($client, $mount, $path) : null;
                    $version = ($metadata['version'] ?? 0) > 0 ? $metadata['version'] : null;
                    // A deleted or destroyed version still gives a token, and the machine would only get a 404 unwrapping it.
                    if ($version !== null && ! $metadata['readable']) {
                        throw new IntegrationFailed(self::say('The newest version of :path (version :version) was deleted or destroyed, so :names can’t be read. Undelete it or write a new version, then deploy again.', ['path' => $path, 'version' => (string) $version, 'names' => implode(', ', array_keys($settings))]), IntegrationFailed::NOT_FOUND, 404);
                    }
                    if ($kv === 2) {
                        $versions[self::secretPath($mount, $kv, $path)] = $version;
                    }
                    if (isset($metadata['created'])) {
                        $created[self::secretPath($mount, $kv, $path)] = $metadata['created'];
                    }
                    $wrap = $this->wrap($client, $path, array_keys($settings), $version);
                    $wraps[] = array_filter(['token' => $wrap['token'], 'expires_at' => $wrap['expires_at'], 'path' => $withPath ? $path : null, 'env' => $settings], fn (mixed $value) => $value !== null);
                }
            } finally {
                // A wrapping token doesn't hang off the one that asked for it, so giving that back keeps them.
                if ($signedIn) {
                    $client->revokeSelf();
                }
            }
        } catch (IntegrationFailed $e) {
            throw new RuntimeException(self::say('The secrets for this deploy couldn’t be fetched from OpenBao (:label). :reason', ['label' => $integration->label, 'reason' => $e->getMessage()]), previous: $e);
        }

        return [
            'env' => array_diff_key($env, $references),
            'secrets' => array_filter(['address' => $address, 'namespace' => $namespace, 'kv' => $kv, 'wraps' => $wraps], fn (mixed $value) => $value !== null),
            'read' => [
                'integration' => $integration->id,
                'account' => $integration->label,
                'secrets' => array_values(array_unique(array_map(fn (string $path) => self::secretPath($mount, $kv, $path), array_keys($bySecret)))),
                'settings' => array_keys($references),
                'versions' => $versions,
                'created' => $created,
            ],
        ];
    }

    /**
     * The one connected OpenBao whose mount every reference is in.
     *
     * @param  array<string, array{path: string, key: string}>  $references
     *
     * @throws RuntimeException
     */
    private function account(Workspace $workspace, array $references): Integration
    {
        /** @var array<int, Integration> $accounts */
        $accounts = $workspace->integrations()->where('provider', 'openbao')->orderBy('id')->get()->all();
        if ($accounts === []) {
            throw new RuntimeException(self::say(':name points at a secret in OpenBao, but this workspace has no OpenBao connected. Connect one in Integrations.', ['name' => (string) array_key_first($references)]));
        }
        $chosen = null;
        foreach ($references as $name => $reference) {
            $holding = self::holding($accounts, $reference['path']);
            if ($holding === []) {
                throw new RuntimeException(self::say(':name points at :path, which isn’t in the mount of a connected OpenBao. Start it with the mount, like bao://:mount/shop#KEY.', ['name' => $name, 'path' => $reference['path'], 'mount' => (string) ($accounts[0]->meta['mount'] ?? OpenBaoProvider::DEFAULT_MOUNT)]));
            }
            if (count($holding) > 1) {
                throw new RuntimeException(self::say(':name points at :path, and more than one connected OpenBao has that mount. Disconnect one, so it’s clear which is meant.', ['name' => $name, 'path' => $reference['path']]));
            }
            if ($chosen !== null && $chosen->id !== $holding[0]->id) {
                throw new RuntimeException('This app’s secret references point at more than one OpenBao. An app reads its secrets from one.');
            }
            $chosen = $holding[0];
        }
        assert($chosen !== null);

        return $chosen;
    }

    /**
     * Why one of the references in $set can't be saved, or null: one
     * outside the paths its account allows, or one that isn't a reference.
     * Anything else (no account, an unknown mount) is said when it's
     * deployed.
     *
     * @param  array<array-key, mixed>  $set
     */
    public static function refusal(Workspace $workspace, array $set): ?string
    {
        // With no OpenBao, bao:// is only text, as it is when deployed.
        if (! self::usedBy($workspace)) {
            return null;
        }
        try {
            $references = self::in($set);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        if ($references === []) {
            return null;
        }
        /** @var array<int, Integration> $accounts */
        $accounts = $workspace->integrations()->where('provider', 'openbao')->orderBy('id')->get()->all();
        foreach ($references as $name => $reference) {
            foreach (self::holding($accounts, $reference['path']) as $account) {
                if (! self::allows($account, $reference['path'])) {
                    return self::outside($account, $name, $reference['path']);
                }
            }
        }

        return null;
    }

    /**
     * The paths an account lets settings point at, as saved. None means any
     * path its sign-in can read.
     *
     * @return list<string>
     */
    public static function allowedPaths(Integration $account): array
    {
        return array_values(array_filter((array) $account->setting('paths', []), 'is_string'));
    }

    /**
     * A path as an allowed path is saved: no leading or trailing slash, no
     * empty segments, and null when it isn't one, like one with a . or ..
     * segment, a wildcard, or outside the account's mount. On a version 2
     * mount it's saved the way a reference is usually written, without
     * data/ (secret/data/apps is saved as secret/apps), so the two spellings
     * are one entry. A secret whose own name starts with data/ keeps data/
     * twice, as its reference does.
     */
    public static function allowedPath(Integration $account, string $path): ?string
    {
        $path = self::tidy($path);
        if (array_intersect(explode('/', $path), ['.', '..']) !== [] || preg_match(self::PREFIX, $path) !== 1) {
            return null;
        }
        $mount = (string) ($account->meta['mount'] ?? '');
        if ($mount === '' || ($path !== $mount && ! str_starts_with($path, $mount.'/'))) {
            return null;
        }
        if ($path === $mount || (int) ($account->meta['kv'] ?? 2) === 1) {
            return $path;
        }
        $secret = substr(self::apiPath($mount, 2, $path), strlen($mount.'/data/'));

        return $mount.'/'.(str_starts_with($secret, 'data/') ? 'data/'.$secret : $secret);
    }

    /**
     * The saved paths that aren't in the account's mount any more, after
     * the mount was changed: they allow nothing. They're kept, and shown as
     * that, so a narrowed list never turns into one that allows everything.
     *
     * @return list<string>
     */
    public static function stalePaths(Integration $account): array
    {
        return array_values(array_filter(self::allowedPaths($account), fn (string $path) => self::allowedPath($account, $path) === null));
    }

    /** A typed path without spaces around it, a slash at either end or empty segments. */
    public static function tidy(string $path): string
    {
        return trim((string) preg_replace('#/+#', '/', trim($path)), '/');
    }

    /**
     * Whether a reference's path is one the account allows: always when it
     * has no list, otherwise when it's in one of them, segment by segment
     * and case by case as OpenBao reads paths. Both sides are compared as
     * the path OpenBao is asked for, so secret/apps and secret/data/apps
     * are the same on a version 2 mount, and secret/app doesn't allow
     * secret/apps-other.
     */
    public static function allows(Integration $account, string $path): bool
    {
        $allowed = self::allowedPaths($account);
        if ($allowed === []) {
            return true;
        }
        $mount = (string) ($account->meta['mount'] ?? '');
        $kv = (int) ($account->meta['kv'] ?? 2) === 1 ? 1 : 2;
        if ($mount === '' || ! str_starts_with($path, $mount.'/')) {
            return false;
        }
        $wanted = self::apiPath($mount, $kv, $path);
        foreach ($allowed as $prefix) {
            if ($prefix === $mount) {
                return true;
            }
            if (! str_starts_with($prefix, $mount.'/')) {
                continue;
            }
            $prefix = self::apiPath($mount, $kv, $prefix);
            if ($wanted === $prefix || str_starts_with($wanted, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The connected accounts whose mount $path starts with.
     *
     * @param  array<int, Integration>  $accounts
     * @return list<Integration>
     */
    private static function holding(array $accounts, string $path): array
    {
        return array_values(array_filter($accounts, function (Integration $account) use ($path) {
            $mount = (string) ($account->meta['mount'] ?? '');

            return $mount !== '' && str_starts_with($path, $mount.'/');
        }));
    }

    private static function outside(Integration $account, string $name, string $path): string
    {
        return self::say(':name points at :path, which :label doesn’t allow. It allows :paths. Someone who can manage settings can change that in Integrations.', [
            'name' => $name,
            'path' => $path,
            'label' => $account->label,
            'paths' => implode(', ', self::allowedPaths($account)),
        ]);
    }

    /**
     * @param  list<string>  $settings
     * @param  int|null  $version  the one to read on a version 2 mount, or null for the newest
     * @return array{token: string, expires_at: int|null}
     *
     * @throws IntegrationFailed
     */
    private function wrap(OpenBaoClient $client, string $path, array $settings, ?int $version = null): array
    {
        try {
            return $client->wrapped($path, self::WRAP_TTL, $version === null ? [] : ['version' => $version]);
        } catch (IntegrationFailed $e) {
            throw match (true) {
                $e->field !== null => $e,
                $e->status === 403 => new IntegrationFailed(self::say('Its sign-in can’t read the secret for :names. Give its policy read on :path.', ['names' => implode(', ', $settings), 'path' => $path]), IntegrationFailed::PERMISSION, 403),
                $e->status === 404 && $version !== null => new IntegrationFailed(self::say('It has no version :version of :path, which :names points at. Deploy again to read its newest version.', ['version' => (string) $version, 'names' => implode(', ', $settings), 'path' => $path]), IntegrationFailed::NOT_FOUND, 404),
                $e->status === 404 => new IntegrationFailed(self::say('It has no secret at :path, which :names points at.', ['names' => implode(', ', $settings), 'path' => $path]), IntegrationFailed::NOT_FOUND, 404),
                default => $e,
            };
        }
    }

    /**
     * A machine says OpenBao turned down one of a deploy's tokens while it
     * still had time left, so it may already have been used. The deploy
     * failed on the machine; this puts it in the activity log, naming the
     * settings, never a value or a token.
     *
     * @param  array<array-key, mixed>  $event  the daemon's event: service, and data with host and settings
     */
    public static function tokenUsed(Machine $machine, array $event): void
    {
        self::tokenEvent($machine, $event, 'used');
    }

    /**
     * A machine says one of a deploy's tokens wasn't made for the path the
     * panel named, or was made by sys/wrapping/wrap, so it stopped the
     * deploy without unwrapping it.
     *
     * @param  array<array-key, mixed>  $event  the daemon's event: service, and data with host, settings, path and reason
     */
    public static function tokenMismatch(Machine $machine, array $event): void
    {
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $path = $data['path'] ?? null;
        $reason = $data['reason'] ?? null;
        self::tokenEvent($machine, $event, 'mismatch', array_filter([
            // The panel's own API path, as it sent it. Anything that isn't one is dropped, not stored.
            'path' => is_string($path) && strlen($path) <= self::MAX_PATH + 5 && preg_match(self::PATH, $path) === 1 ? $path : null,
            'reason' => in_array($reason, self::MISMATCH_REASONS, true) ? $reason : null,
        ], fn (?string $value) => $value !== null));
    }

    /**
     * A machine says OpenBao turned down one of a deploy's tokens with no
     * time left, or with no expiry to tell: it may have run out, been
     * revoked or been used.
     *
     * @param  array<array-key, mixed>  $event  the daemon's event: service, and data with host and settings
     */
    public static function tokenInvalid(Machine $machine, array $event): void
    {
        self::tokenEvent($machine, $event, 'invalid');
    }

    /**
     * @param  array<array-key, mixed>  $event
     * @param  array<string, string>  $extra  what else of the event's data to keep, already checked
     */
    private static function tokenEvent(Machine $machine, array $event, string $kind, array $extra = []): void
    {
        $named = is_string($event['service'] ?? null) ? mb_substr($event['service'], 0, 100) : null;
        $app = self::deployedApp($machine, $named);
        // Once per app, machine and kind every few minutes: a daemon that sends the event again adds nothing.
        // An app the panel deployed there is keyed on its own name. A name it doesn't know is keyed on
        // that name too, but only a few such names get an entry per machine, so a machine can't fill
        // the activity log by changing the name it sends.
        $quiet = 'openbao:token-'.$kind.':'.$machine->id;
        if (! Cache::add($quiet.':'.hash('sha256', $app ?? $named ?? ''), true, self::TOKEN_USED_QUIET)) {
            return;
        }
        if ($app === null) {
            Cache::add($quiet.':unnamed', 0, self::TOKEN_USED_QUIET);
            if (Cache::increment($quiet.':unnamed') > self::TOKEN_USED_UNNAMED) {
                return;
            }
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $settings = array_values(array_filter(
            array_map(fn (string $name) => mb_substr(trim($name), 0, 100), explode(',', is_string($data['settings'] ?? null) ? $data['settings'] : '')),
            fn (string $name) => $name !== '',
        ));
        Activity::system($machine->workspace_id, 'secret.token_'.$kind, $app ?? $named, $machine, [
            'host' => is_string($data['host'] ?? null) ? mb_substr($data['host'], 0, 255) : null,
            'settings' => array_slice($settings, 0, 50),
            ...$extra,
        ]);
    }

    /**
     * The app $service names, as the panel knows it: one it sent this
     * machine a deploy for lately. Tokens are only good for minutes, so the
     * deploy that carried the used one is recent. Null for any other name.
     */
    private static function deployedApp(Machine $machine, ?string $service): ?string
    {
        if ($service === null || $service === '') {
            return null;
        }
        $deploy = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $service)
            ->where('updated_at', '>=', now()->subDay())
            ->latest('updated_at')
            ->first();

        return $deploy?->service;
    }

    /**
     * A client signed in as the account, and whether its token was made for
     * this (an AppRole login) and should be given back when done. $quick
     * asks once with a short timeout (OpenBaoClient::quick()), for a deploy.
     *
     * @return array{0: OpenBaoClient, 1: bool}
     *
     * @throws IntegrationFailed
     */
    public static function signIn(Integration $integration, bool $quick = false): array
    {
        $meta = $integration->meta ?? [];
        $namespace = is_string($meta['namespace'] ?? null) && $meta['namespace'] !== '' ? $meta['namespace'] : null;
        $client = new OpenBaoClient((string) ($meta['address'] ?? $integration->credential('url')), '', $namespace);
        if ($quick) {
            $client = $client->quick();
        }
        $roleId = $integration->credential('role_id');
        if ($roleId === '') {
            return [$client->withToken($integration->credential('secret')), false];
        }
        $login = $client->login($roleId, $integration->credential('secret'), $integration->credential('auth_mount') ?: OpenBaoProvider::DEFAULT_AUTH_MOUNT);

        return [$client->withToken($login['token']), true];
    }

    /**
     * A secret's path as people write it, from its API path: on a version 2
     * mount secret/data/shop is secret/shop, and the secret data/x, at
     * secret/data/data/x, is secret/data/data/x, so apiPath() takes either
     * back to where it came from.
     */
    public static function secretPath(string $mount, int $kv, string $apiPath): string
    {
        $secret = substr($apiPath, strlen($mount) + 1);
        if ($kv === 2 && str_starts_with($secret, 'data/')) {
            $secret = substr($secret, 5);
            if (str_starts_with($secret, 'data/')) {
                $secret = 'data/'.$secret;
            }
        }

        return $mount.'/'.$secret;
    }

    /**
     * A secret's metadata on a version 2 mount (OpenBaoClient::metadata()),
     * or null when it can't be told (the sign-in can't read metadata, or
     * OpenBao didn't answer): knowing it is never worth failing a deploy for.
     *
     * @param  string  $path  the secret as people write it or its API path
     * @return array{version: int, created: string|null, readable: bool, destroyed: bool}|null
     */
    public static function metadataOf(OpenBaoClient $client, string $mount, string $path): ?array
    {
        try {
            return $client->metadata($mount.'/metadata/'.substr(self::apiPath($mount, 2, $path), strlen($mount) + 6));
        } catch (IntegrationFailed) {
            return null;
        }
    }

    /** @param  array<string, string>  $replace */
    private static function say(string $text, array $replace): string
    {
        return strtr($text, array_combine(array_map(fn (string $key) => ':'.$key, array_keys($replace)), array_values($replace)));
    }

    /**
     * Where the API reads a secret: on a version 2 mount its data is under
     * data/, which a reference may leave out or spell out.
     */
    private static function apiPath(string $mount, int $kv, string $path): string
    {
        $secret = substr($path, strlen($mount) + 1);
        if ($kv === 2 && ! str_starts_with($secret, 'data/')) {
            $secret = 'data/'.$secret;
        }

        return $mount.'/'.$secret;
    }
}
