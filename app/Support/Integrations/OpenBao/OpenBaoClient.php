<?php

namespace App\Support\Integrations\OpenBao;

use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\ProviderClient;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * OpenBao's HTTP API (openbao.org/docs/api), signed in with a token in
 * X-Vault-Token, in a namespace when one is given. The address is pinned for
 * every request (PinnedAddress).
 */
final class OpenBaoClient extends ProviderClient
{
    /** Why the last connection failed, when it failed before any response (a certificate it doesn't trust). */
    private ?string $transportError = null;

    /** OpenBao's own words for the last failed response, null when its body had none. */
    private ?string $said = null;

    /** @param  ArrayObject<string, array<string, mixed>>|null  $pinned  the host's lookup, shared by the clients made from one quick() */
    public function __construct(
        private readonly string $address,
        #[\SensitiveParameter] private readonly string $token = '',
        private readonly ?string $namespace = null,
        private readonly int $wrapTtl = 0,
        private readonly bool $quick = false,
        private readonly ?float $deadline = null,
        private readonly ?ArrayObject $pinned = null,
    ) {}

    public const string HTTPS_ONLY = 'ServerOS connects to OpenBao only over https, and this address uses http. Use the https:// address OpenBao answers at, like https://bao.example.com:8200.';

    /** How long a deploy waits for OpenBao, in seconds, once, before it's refused: see quick(). */
    public const int QUICK_TIMEOUT = 5;

    /** How long a deploy waits for OpenBao in all, in seconds, however many secrets it reads: see quick(). */
    public const int DEADLINE = 20;

    /**
     * The same client, asking once with a short timeout. For a deploy being
     * sent: an OpenBao that takes the connection and never answers then
     * holds the request for seconds, not the minute three tries can take.
     *
     * Every call it and the clients made from it make (the sign-in, each
     * wrapped read, giving the token back) shares one deadline, $within
     * seconds from now: each waits at most what's left of it, and none is
     * made once it has passed. Many secrets then can't hold the request for
     * minutes, and the first token is still fresh when the job goes.
     *
     * The host is looked up once for all of them, before the first call, and
     * every call is pinned to that answer (PinnedAddress). No lookup is
     * started once the deadline has passed, and one that ends after it
     * refuses the deploy before anything is sent. PHP's lookups take no
     * timeout, so a lookup already under way is bounded only by the
     * system's resolver (the timeout and attempts in resolv.conf).
     */
    public function quick(int $within = self::DEADLINE): self
    {
        return new self($this->address, $this->token, $this->namespace, $this->wrapTtl, true, self::now() + $within, new ArrayObject);
    }

    /** The address as it's kept, from what was typed (a /v1 on the end is dropped). */
    public static function normalise(?string $url): ?string
    {
        return PinnedAddress::normalise($url, '#/v1$#');
    }

    /**
     * Whether the server is set up and unsealed, and its version. It needs no
     * token, and answers 200 when it's a standby (a performance standby too),
     * sealed or new.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return (new self($this->address))->get('sys/health', ['standbyok' => 'true', 'perfstandbyok' => 'true', 'sealedcode' => 200, 'uninitcode' => 200]);
    }

    /**
     * Swaps an AppRole's role ID and secret ID for a short-lived token, at
     * the AppRole mounted at auth/{$path}.
     *
     * OpenBao answers a login it has no route for (no AppRole at that path,
     * or another kind of sign-in there) with 403 "permission denied", and a
     * role ID or secret ID it doesn't accept with 400 "invalid role or secret
     * ID", so a 403 here is about the path, never the IDs. Another 400 is
     * shown in OpenBao's words when it gave some; one with no words is about
     * the IDs, the only thing the login sends.
     *
     * @return array{token: string, policies: list<string>}
     *
     * @throws IntegrationFailed
     */
    public function login(string $roleId, #[\SensitiveParameter] string $secretId, string $path = 'approle'): array
    {
        $bare = new self($this->address, '', $this->namespace, 0, $this->quick, $this->deadline, $this->pinned);
        try {
            $auth = $bare->post('auth/'.$path.'/login', ['role_id' => $roleId, 'secret_id' => $secretId])['auth'] ?? null;
        } catch (IntegrationFailed $e) {
            $said = strtolower((string) $bare->said);
            throw match (true) {
                $e->field !== null => $e,
                in_array($e->status, [403, 404], true) || str_contains($said, 'missing client token') => new IntegrationFailed($this->t('OpenBao has no AppRole sign-in at auth/:path. Turn AppRole on there, or check the AppRole path and the namespace.', ['path' => $path]), IntegrationFailed::NOT_FOUND, $e->status, 'auth_mount', $this->t('OpenBao has no AppRole sign-in at that path. Turn AppRole on there, or check the AppRole path and the namespace.')),
                $e->status === 400 && $said !== '' && preg_match('/invalid (?:role|secret)/', $said) !== 1 => new IntegrationFailed($this->t('OpenBao turned the sign-in down: :reason', ['reason' => $e->getMessage()]), IntegrationFailed::CREDENTIALS, 400),
                $e->status === 400 => IntegrationFailed::hint($this->t('OpenBao turned the role ID and secret ID down. Check both are copied in full and the secret ID hasn’t expired or run out of uses.'), IntegrationFailed::CREDENTIALS, 400),
                default => $e,
            };
        }
        $auth = is_array($auth) ? $auth : [];
        $token = $auth['client_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new IntegrationFailed($this->t('OpenBao didn’t give a token for that AppRole.'), IntegrationFailed::UNAVAILABLE);
        }

        return ['token' => $token, 'policies' => array_values(array_unique([...self::strings($auth['token_policies'] ?? []), ...self::strings($auth['policies'] ?? [])]))];
    }

    /**
     * What the token is: its policies and when it runs out.
     *
     * @return array{policies: list<string>, expires: string|null}
     *
     * @throws IntegrationFailed
     */
    public function lookup(): array
    {
        try {
            $data = $this->get('auth/token/lookup-self')['data'] ?? [];
        } catch (IntegrationFailed $e) {
            throw $e->status === 403
                ? IntegrationFailed::hint($this->t('OpenBao turned the token down. Check it’s copied in full, hasn’t expired and has the default policy.'), IntegrationFailed::CREDENTIALS, 403)
                : $e;
        }
        $data = is_array($data) ? $data : [];

        return [
            'policies' => self::strings($data['policies'] ?? []),
            'expires' => is_string($expires = $data['expire_time'] ?? null) && strtotime($expires) !== false ? $expires : null,
        ];
    }

    /**
     * The mount a path is in, as this token sees it: its own path, its type
     * and, for a key-value mount, its version.
     *
     * @return array{path: string, type: string, version: int}
     *
     * @throws IntegrationFailed
     */
    public function mount(string $mount): array
    {
        $data = $this->get('sys/internal/ui/mounts/'.$mount)['data'] ?? [];
        $data = is_array($data) ? $data : [];
        $options = is_array($data['options'] ?? null) ? $data['options'] : [];

        return [
            'path' => trim(is_string($data['path'] ?? null) ? $data['path'] : '', '/'),
            'type' => is_string($data['type'] ?? null) ? $data['type'] : '',
            'version' => (int) ($options['version'] ?? 1) === 2 ? 2 : 1,
        ];
    }

    /** Gives back a token login() made, so checks don't leave tokens behind. */
    public function revokeSelf(): void
    {
        try {
            $this->post('auth/token/revoke-self');
        } catch (IntegrationFailed) {
        }
    }

    public function withToken(#[\SensitiveParameter] string $token): self
    {
        return new self($this->address, $token, $this->namespace, 0, $this->quick, $this->deadline, $this->pinned);
    }

    /**
     * Reads a secret wrapped: OpenBao keeps the answer and gives a
     * single-use token for it that runs out after $ttl seconds, so the
     * values never come here. Whoever unwraps the token gets them, once.
     * Also says when it runs out, in Unix seconds (wrap_info's creation_time
     * plus its ttl), or null when OpenBao didn't say.
     *
     * @param  string  $path  the API path, like secret/data/shop
     * @param  array<string, int>  $query  like ['version' => 3]: it isn't part of wrap_info's creation_path
     * @return array{token: string, expires_at: int|null}
     *
     * @throws IntegrationFailed
     */
    public function wrapped(string $path, int $ttl, array $query = []): array
    {
        $answer = (new self($this->address, $this->token, $this->namespace, max(1, $ttl), $this->quick, $this->deadline, $this->pinned))->get($path, $query);
        $info = $answer['wrap_info'] ?? null;
        $token = is_array($info) ? ($info['token'] ?? null) : null;
        // A proxy that drops X-Vault-Wrap-TTL gets the plain secret here instead: it's refused, never kept, logged or put in the message.
        if (! is_string($token) || $token === '') {
            throw new IntegrationFailed($this->t('OpenBao answered without a one-time token for the secret. Check nothing between ServerOS and OpenBao drops the X-Vault-Wrap-TTL header.'), IntegrationFailed::UNAVAILABLE);
        }
        $created = $info['creation_time'] ?? null;
        $lasts = $info['ttl'] ?? null;
        $expires = null;
        if (is_string($created) && is_int($lasts) && $lasts > 0) {
            try {
                // RFC 3339, with up to nine digits of a second: only whole seconds are needed.
                $expires = CarbonImmutable::parse(preg_replace('/(\.\d{6})\d+/', '$1', $created) ?? $created)->getTimestamp() + $lasts;
            } catch (Throwable) {
                $expires = null;
            }
        }

        return ['token' => $token, 'expires_at' => $expires];
    }

    /**
     * A secret's metadata on a version 2 mount, which holds no values: its
     * newest version, when the secret was made (created_time, new when it's
     * deleted and made again, though its versions start at 1 again), and
     * whether that version can be read (not deleted or destroyed), and
     * whether it was destroyed, which can't be undone. Version 0 when there
     * is no such secret. Null when the sign-in can't read the metadata, so
     * none of it is known.
     *
     * @param  string  $path  the metadata's API path, like secret/metadata/shop
     * @return array{version: int, created: string|null, readable: bool, destroyed: bool}|null
     *
     * @throws IntegrationFailed when OpenBao can't be asked at all
     */
    public function metadata(string $path): ?array
    {
        try {
            $data = $this->get($path)['data'] ?? null;
        } catch (IntegrationFailed $e) {
            if (in_array($e->status, [403, 404], true) && $e->field === null) {
                return $e->status === 404 ? ['version' => 0, 'created' => null, 'readable' => false, 'destroyed' => false] : null;
            }
            throw $e;
        }
        $version = is_array($data) ? ($data['current_version'] ?? null) : null;
        if (! is_int($version)) {
            return null;
        }
        $created = is_string($data['created_time'] ?? null) && $data['created_time'] !== '' ? $data['created_time'] : null;
        // Metadata with no version written yet: there's nothing to read.
        if ($version < 1) {
            return ['version' => 0, 'created' => $created, 'readable' => false, 'destroyed' => false];
        }
        $newest = is_array($data['versions'][(string) $version] ?? null) ? $data['versions'][(string) $version] : [];
        $deleted = false;
        if (is_string($newest['deletion_time'] ?? null) && $newest['deletion_time'] !== '') {
            try {
                $deleted = CarbonImmutable::parse($newest['deletion_time'])->isPast();
            } catch (Throwable) {
                // A deletion time that isn't one: taken as deleted, so the deploy is refused before anything is sent.
                $deleted = true;
            }
        }

        $destroyed = ($newest['destroyed'] ?? false) === true;

        return [
            'version' => $version,
            'created' => $created,
            'readable' => ! $deleted && ! $destroyed,
            'destroyed' => $destroyed,
        ];
    }

    protected function baseUrl(): string
    {
        return $this->address.'/v1';
    }

    protected function providerName(): string
    {
        return 'OpenBao';
    }

    protected function headers(): array
    {
        return array_filter([
            'User-Agent' => 'ServerOS',
            'X-Vault-Token' => $this->token,
            'X-Vault-Namespace' => (string) $this->namespace,
            'X-Vault-Wrap-TTL' => $this->wrapTtl > 0 ? (string) $this->wrapTtl : '',
        ], fn (string $value) => $value !== '');
    }

    /**
     * A namespace OpenBao doesn't have, which it answers on any route with 404
     * "namespace not found" before it looks at the token or the path.
     */
    protected function failure(Response $response): ?IntegrationFailed
    {
        $this->said = $this->providerMessage($response);
        if ($response->status() === 404 && $this->namespace !== null && str_contains(strtolower((string) $this->providerMessage($response)), 'namespace not found')) {
            return new IntegrationFailed($this->t('OpenBao has no namespace :namespace. Check its path, or leave it empty for the root namespace.', ['namespace' => $this->namespace]), IntegrationFailed::NOT_FOUND, 404, 'namespace', $this->t('OpenBao has no namespace at that path. Check it, or leave it empty for the root namespace.'));
        }

        return null;
    }

    protected function providerMessage(Response $response): ?string
    {
        $message = $response->json('errors.0');

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    protected function request(): PendingRequest
    {
        if (! $this->quick) {
            return parent::request()->withOptions(PinnedAddress::options($this->address));
        }
        // The deadline before the host is looked up, and again after: a slow lookup counts too.
        $this->timeLeft();
        $options = $this->pinnedOptions();
        $wait = min(self::QUICK_TIMEOUT, $this->timeLeft());

        return parent::request()->withOptions($options)->timeout($wait)->connectTimeout($wait)->retry(1, 0, throw: false);
    }

    /**
     * Seconds left before the deadline, to the millisecond, or QUICK_TIMEOUT
     * when there's none.
     *
     * @throws IntegrationFailed once it has passed
     */
    private function timeLeft(): float
    {
        if ($this->deadline === null) {
            return self::QUICK_TIMEOUT;
        }
        $left = round($this->deadline - self::now(), 3);
        if ($left <= 0) {
            throw $this->late();
        }

        return $left;
    }

    /**
     * PinnedAddress's options for the address, looked up once and kept for
     * every client made from the same quick() one, so a deploy waits on one
     * lookup however many calls it makes.
     *
     * @return array<string, mixed>
     *
     * @throws IntegrationFailed
     */
    private function pinnedOptions(): array
    {
        if ($this->pinned === null) {
            return PinnedAddress::options($this->address);
        }
        if (! $this->pinned->offsetExists('options')) {
            $this->pinned->offsetSet('options', PinnedAddress::options($this->address));
        }

        return $this->pinned->offsetGet('options');
    }

    private function late(): IntegrationFailed
    {
        return new IntegrationFailed($this->t('OpenBao took longer than :seconds seconds in all to answer for this deploy. Check it’s answering quickly, then deploy again.', ['seconds' => self::DEADLINE]), IntegrationFailed::UNAVAILABLE);
    }

    /** Now in Unix seconds, to the millisecond, from the app's clock so tests can move it. */
    private static function now(): float
    {
        return CarbonImmutable::now()->getTimestampMs() / 1000;
    }

    // A certificate problem is kept to be said in words, and not tried again: it won't fix itself in a second.
    protected function retryable(?Throwable $e, ?string $method): bool
    {
        if ($e instanceof ConnectionException) {
            $this->transportError = $e->getMessage();
            if (self::untrusted($e->getMessage())) {
                return false;
            }
        }

        return parent::retryable($e, $method);
    }

    /** Https only, before anything is sent, even self-hosted and on loopback: most calls carry a token or secret ID, and machines fetch over https too. */
    protected function send(string $method, string $path, array $options): array
    {
        if (strtolower((string) parse_url($this->address, PHP_URL_SCHEME)) !== 'https') {
            throw IntegrationFailed::hint($this->t(self::HTTPS_ONLY), IntegrationFailed::INSECURE, field: 'url');
        }
        try {
            return parent::send($method, $path, $options);
        } catch (IntegrationFailed $e) {
            throw match (true) {
                $e->reason === IntegrationFailed::UNAVAILABLE && $e->status === null && $this->transportError !== null && self::untrusted($this->transportError) => new IntegrationFailed($this->t('ServerOS doesn’t trust the certificate at :host. Use an address whose certificate is from a public authority, like Let’s Encrypt, and names that host.', ['host' => PinnedAddress::host($this->address)]), IntegrationFailed::INVALID, null, 'url', $this->t('ServerOS doesn’t trust that address’s certificate. Use an address whose certificate is from a public authority, like Let’s Encrypt, and names that host.')),
                // A call cut short by the deadline says so, not that OpenBao couldn't be reached.
                $e->reason === IntegrationFailed::UNAVAILABLE && $e->status === null && $this->deadline !== null && self::now() >= $this->deadline => $this->late(),
                default => $e,
            };
        } finally {
            $this->transportError = null;
        }
    }

    /** Whether a connection failed in the TLS handshake because of the certificate (the same signs ProxmoxClient reads). */
    private static function untrusted(string $error): bool
    {
        return preg_match('/SSL certificate problem|self[- ]signed certificate|unable to get local issuer|certificate verify failed|no alternative certificate subject name|SSL: certificate subject name|cURL error (?:51|60)\b/i', $error) === 1;
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], fn (mixed $value) => is_string($value) && $value !== ''));
    }
}
