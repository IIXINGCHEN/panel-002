<?php

namespace App\Support\Integrations\OpenBao;

use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\Integration;
use App\Support\Integrations\Capability;
use App\Support\Integrations\ConnectedAccount;
use App\Support\Integrations\ConnectField;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\Provider;
use App\Support\Integrations\WorkspaceIntegrations;
use Carbon\CarbonImmutable;

/**
 * OpenBao, one you run yourself. A workspace connects it with an AppRole or
 * a token whose policy reads one key-value mount. Connecting only signs in
 * and checks the sign-in can see the mount: nothing reads a secret from it
 * yet.
 */
final class OpenBaoProvider extends Provider
{
    public const string DEFAULT_MOUNT = 'secret';

    public const string DEFAULT_AUTH_MOUNT = 'approle';

    private const string PATH = '/^[A-Za-z0-9][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9][A-Za-z0-9_.-]*)*$/';

    public function key(): string
    {
        return 'openbao';
    }

    public function name(): string
    {
        return 'OpenBao';
    }

    public function ability(): string
    {
        return WorkspaceIntegrations::SETTINGS;
    }

    public function fields(): array
    {
        return [
            new ConnectField(
                key: 'url',
                label: self::t('OpenBao address'),
                secret: false,
                help: self::t('The address OpenBao’s API answers at, like https://bao.example.com:8200.'),
                placeholder: 'https://bao.example.com:8200',
                rules: ['required', 'string', 'max:200'],
            ),
            new ConnectField(
                key: 'role_id',
                label: self::t('AppRole role ID'),
                secret: false,
                help: self::t('Only for an AppRole. Leave it empty to sign in with a token.'),
                rules: ['nullable', 'string', 'max:200', 'regex:/^\S+$/'],
            ),
            new ConnectField(
                key: 'auth_mount',
                label: self::t('AppRole path'),
                secret: false,
                help: self::t('Only for an AppRole turned on at another path than approle, like apps-approle for auth/apps-approle.'),
                placeholder: self::DEFAULT_AUTH_MOUNT,
                rules: ['nullable', 'string', 'max:100'],
                value: self::DEFAULT_AUTH_MOUNT,
            ),
            new ConnectField(
                key: 'secret',
                label: self::t('AppRole secret ID or token'),
                help: self::t('The AppRole’s secret ID, or a token. Give it the default policy and one that only reads the mount below. A root token is refused. Connecting and each Check again sign in with the secret ID, so make it with no use limit; a TTL is fine.'),
                link: 'https://openbao.org/docs/auth/approle/',
                linkLabel: self::t('How AppRole works'),
                placeholder: self::t('Paste the secret ID or token'),
                rules: ['required', 'string', 'min:8', 'max:500', 'regex:/^\S+$/'],
            ),
            new ConnectField(
                key: 'mount',
                label: self::t('Secrets mount'),
                secret: false,
                help: self::t('The key-value mount your secrets are in.'),
                placeholder: self::DEFAULT_MOUNT,
                rules: ['nullable', 'string', 'max:100'],
                value: self::DEFAULT_MOUNT,
            ),
            new ConnectField(
                key: 'namespace',
                label: self::t('Namespace'),
                secret: false,
                help: self::t('Only if you use namespaces. Leave it empty for the root namespace.'),
                rules: ['nullable', 'string', 'max:200'],
            ),
        ];
    }

    public function capabilities(): array
    {
        return [Capability::SecretsMount, Capability::SecretSettings];
    }

    public function verify(array $credentials): ConnectedAccount
    {
        $address = OpenBaoClient::normalise($credentials['url'] ?? null)
            ?? throw new IntegrationFailed(self::t('That isn’t an OpenBao address. Use the https:// address its API answers at.'), field: 'url');
        $mount = self::path($credentials['mount'] ?? null, self::DEFAULT_MOUNT)
            ?? throw IntegrationFailed::hint(self::t('Use the mount’s path, like secret or apps/kv.'), field: 'mount');
        $namespace = self::path($credentials['namespace'] ?? null, '');
        // No longer than machines take (the daemon's valid_namespace), since they send it too.
        if ($namespace === null || strlen($namespace) > 256) {
            throw IntegrationFailed::hint(self::t('Use the namespace’s path, like team-a or team-a/prod.'), field: 'namespace');
        }
        // Taken as it is, never with a leading auth/ dropped: Check again reads back what was saved, so dropping one would turn a path saved as auth/team-login into team-login.
        $authMount = self::path($credentials['auth_mount'] ?? null, self::DEFAULT_AUTH_MOUNT)
            ?? throw IntegrationFailed::hint(self::t('Use the AppRole’s path, like approle or apps-approle.'), field: 'auth_mount');
        $roleId = trim((string) ($credentials['role_id'] ?? ''));
        $secret = (string) ($credentials['secret'] ?? '');

        $client = new OpenBaoClient($address, '', $namespace === '' ? null : $namespace);
        try {
            $health = $client->health();
        } catch (IntegrationFailed $e) {
            throw $e->status !== null && $e->status < 500
                ? IntegrationFailed::hint(self::t('That address answered, but not the way OpenBao does. Check it’s your OpenBao’s API address.'), IntegrationFailed::INVALID, $e->status, 'url')
                : new IntegrationFailed($e->getMessage(), $e->reason, $e->status, 'url', $e->hint);
        }
        $version = $health['version'] ?? null;
        if (! is_string($version) || $version === '') {
            throw new IntegrationFailed(self::t('That address answered, but not the way OpenBao does. Check it’s your OpenBao’s API address.'), field: 'url');
        }
        if (($health['initialized'] ?? true) === false) {
            throw IntegrationFailed::hint(self::t('That OpenBao isn’t set up yet. Initialize it, then try again.'), IntegrationFailed::UNAVAILABLE, field: 'url');
        }
        if (($health['sealed'] ?? false) === true) {
            throw IntegrationFailed::hint(self::t('That OpenBao is sealed. Unseal it, then try again.'), IntegrationFailed::UNAVAILABLE, field: 'url');
        }

        $expires = null;
        if ($roleId !== '') {
            $login = $client->login($roleId, $secret, $authMount);
            $client = $client->withToken($login['token']);
            $policies = $login['policies'];
        } else {
            $client = $client->withToken($secret);
            ['policies' => $policies, 'expires' => $expires] = $client->lookup();
        }

        try {
            if (in_array('root', $policies, true)) {
                throw IntegrationFailed::hint(self::t('That signs in as root. Use an AppRole or token with a policy that only reads your secrets mount.'), IntegrationFailed::PERMISSION, field: 'secret');
            }
            $kv = $this->keyValue($client, $mount);
        } finally {
            if ($roleId !== '') {
                $client->revokeSelf();
            }
        }

        return new ConnectedAccount(
            PinnedAddress::host($address),
            [
                'address' => $address,
                'version' => $version,
                'cluster' => is_string($health['cluster_name'] ?? null) ? $health['cluster_name'] : null,
                'auth' => $roleId !== '' ? 'approle' : 'token',
                'auth_mount' => $roleId !== '' ? $authMount : null,
                'mount' => $mount,
                'kv' => $kv,
                'namespace' => $namespace === '' ? null : $namespace,
                'policies' => implode(', ', $policies),
                'expires' => $expires,
            ],
            ['url' => $address, 'mount' => $mount, 'namespace' => $namespace, 'auth_mount' => $authMount],
        );
    }

    public function attention(Integration $integration): ?string
    {
        return self::plainHttp($integration) ? self::t('Needs an https address') : null;
    }

    /** Saved at an http:// address before OpenBao was https only: nothing signs in to it any more (OpenBaoClient::send()). */
    public static function plainHttp(Integration $integration): bool
    {
        return ! str_starts_with((string) ($integration->meta['address'] ?? $integration->credential('url')), 'https://');
    }

    public function summary(Integration $integration): string
    {
        return self::t(':mount on :host', [
            'mount' => (string) ($integration->meta['mount'] ?? self::DEFAULT_MOUNT),
            'host' => PinnedAddress::host((string) ($integration->meta['address'] ?? $integration->credential('url'))),
        ]);
    }

    public function usage(Integration $integration): array
    {
        $reads = Activity::query()->where('workspace_id', $integration->workspace_id)->where('action', 'secret.read')->where('meta->integration', $integration->id);
        $last = (clone $reads)->latest('id')->first();
        if ($last === null) {
            return [self::t('No app reads its settings from it yet. Point one at a secret, like bao://:mount/shop#DB_PASSWORD.', ['mount' => (string) ($integration->meta['mount'] ?? self::DEFAULT_MOUNT)])];
        }
        // An app is its name on its machine: two apps called shop on two machines are two. Its copies on
        // other machines (AppNodes) read for it there, so they count as the app on its own machine.
        $recent = (clone $reads)->where('created_at', '>=', now()->subDays(30))->distinct()->get(['machine_id', 'subject']);
        $entries = AppRemote::query()->whereIn('node_machine_id', $recent->pluck('machine_id')->filter()->unique()->all())
            ->whereIn('service', $recent->pluck('subject')->filter()->unique()->all())->get(['machine_id', 'node_machine_id', 'service'])
            ->mapWithKeys(fn (AppRemote $copy) => [$copy->node_machine_id.'|'.$copy->service => $copy->machine_id]);
        $apps = $recent->map(fn (Activity $read) => ($entries[$read->machine_id.'|'.$read->subject] ?? $read->machine_id).'|'.$read->subject)->unique()->count();

        $waiting = array_map(fn (array $app) => self::t(':app on :machine was deployed with an older version of :secrets. Deploy it again to pick up the change.', [
            'app' => $app['service'], 'machine' => $app['machine'], 'secrets' => implode(', ', $app['secrets']),
        ]), SecretRotation::waiting($integration));

        return [
            ...$waiting,
            $apps === 1
                ? self::t('1 app read its settings from it in the last 30 days.')
                : self::t(':count apps read their settings from it in the last 30 days.', ['count' => $apps]),
            self::t('Last: :app on :machine, :when. The activity log has every read, and OpenBao’s own audit log shows the machine unwrapping it.', [
                'app' => (string) $last->subject,
                'machine' => (string) ($last->machine->name ?? self::t('a machine')),
                'when' => $last->created_at->diffForHumans(),
            ]),
        ];
    }

    public function facts(Integration $integration): array
    {
        $meta = $integration->meta ?? [];
        $facts = [
            ['label' => self::t('Address'), 'value' => PinnedAddress::host((string) ($meta['address'] ?? $integration->credential('url')))],
            ['label' => self::t('Version'), 'value' => (string) ($meta['version'] ?? '')],
            ['label' => self::t('Signs in with'), 'value' => match (true) {
                ($meta['auth'] ?? '') !== 'approle' => self::t('Access token'),
                is_string($meta['auth_mount'] ?? null) && $meta['auth_mount'] !== self::DEFAULT_AUTH_MOUNT => self::t('AppRole at auth/:path', ['path' => $meta['auth_mount']]),
                default => 'AppRole',
            }],
            ['label' => self::t('Secrets mount'), 'value' => self::t(':mount (key-value version :version)', ['mount' => (string) ($meta['mount'] ?? ''), 'version' => (int) ($meta['kv'] ?? 2)])],
        ];
        $namespace = $meta['namespace'] ?? null;
        if (is_string($namespace)) {
            $facts[] = ['label' => self::t('Namespace'), 'value' => $namespace];
        }
        if (($meta['policies'] ?? '') !== '') {
            $facts[] = ['label' => self::t('Policies'), 'value' => (string) $meta['policies']];
        }
        $expires = $meta['expires'] ?? null;
        if (is_string($expires)) {
            // What the last check saw: nothing renews the token yet.
            $expires = CarbonImmutable::parse($expires);
            $facts[] = ['label' => $expires->isPast() ? self::t('Token ran out') : self::t('Token runs out'), 'value' => $expires->diffForHumans()];
        }

        return $facts;
    }

    /**
     * The mount's key-value version, once the sign-in is seen to reach it.
     * sys/internal/ui/mounts answers when the policy grants anything on a
     * path in the mount, so this proves the sign-in can see the mount, not
     * that it can read a secret there: reading one comes with step 3.
     *
     * @throws IntegrationFailed
     */
    private function keyValue(OpenBaoClient $client, string $mount): int
    {
        try {
            $found = $client->mount($mount);
        } catch (IntegrationFailed $e) {
            if ($e->field !== null) {
                throw $e; // the namespace or the address, said already
            }
            throw match ($e->status) {
                403 => new IntegrationFailed(self::t('That sign-in can’t see :mount. Give its policy read on that mount, or check the mount’s path.', ['mount' => $mount]), IntegrationFailed::PERMISSION, 403, 'mount', self::t('That sign-in can’t see that mount. Give its policy read on it, or check the mount’s path.')),
                400, 404 => new IntegrationFailed(self::t('OpenBao has no mount at :mount.', ['mount' => $mount]), IntegrationFailed::NOT_FOUND, $e->status, 'mount', self::t('OpenBao has no mount at that path.')),
                default => $e,
            };
        }
        if ($found['path'] !== '' && $found['path'] !== $mount) {
            throw new IntegrationFailed(self::t(':mount is inside the mount :path. Use :path.', ['mount' => $mount, 'path' => $found['path']]), field: 'mount', hint: self::t('That path is inside another mount. Use the mount’s own path.'));
        }
        if ($found['type'] !== 'kv') {
            throw new IntegrationFailed(self::t(':mount isn’t a key-value mount. Use the mount your secrets are in.', ['mount' => $mount]), field: 'mount', hint: self::t('That isn’t a key-value mount. Use the mount your secrets are in.'));
        }

        return $found['version'];
    }

    /** A mount or namespace path without its slashes, $default when empty, null when it isn't one. */
    private static function path(?string $value, string $default): ?string
    {
        $value = trim((string) $value, " \t\n/");
        if ($value === '') {
            return $default;
        }

        return preg_match(self::PATH, $value) === 1 ? $value : null;
    }
}
