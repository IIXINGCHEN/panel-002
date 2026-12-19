<?php

namespace Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * A small stand-in for OpenBao's HTTP API (/v1): health, AppRole login,
 * token lookup and revoke, and the mounts a token can see, so tests never
 * call a real OpenBao. It records every call with the token and namespace
 * it came with. Its failures are the ones a real OpenBao 2.x dev server
 * gives: 404 "namespace not found" for a namespace it doesn't have, 403
 * "permission denied" for a login at a path with no AppRole, 400 "invalid
 * role or secret ID" for IDs it doesn't accept, 473 from sys/health on a
 * performance standby unless perfstandbyok is asked for.
 */
final class FakeOpenBao
{
    public const string TOKEN = 's.fake-openbao-token-for-tests';

    public const string ROLE_ID = 'fake-role-id-0000-4000-8000';

    public const string SECRET_ID = 'fake-secret-id-for-tests-0000';

    public const string LOGIN_TOKEN = 's.fake-openbao-login-token';

    public bool $sealed = false;

    public bool $initialized = true;

    public bool $performanceStandby = false;

    /** When true, the TLS handshake fails the way curl does for a certificate it doesn't trust. */
    public bool $untrusted = false;

    /** @var list<string> the namespaces it has, besides the root one */
    public array $namespaces = ['team-a'];

    /** Where AppRole is turned on (auth/{path}), null when it isn't. */
    public ?string $approle = 'approle';

    /** How many more logins the secret ID allows, null for no limit. */
    public ?int $secretIdUses = null;

    /** A 400 OpenBao gives for the login instead of a token, like a CIDR the secret ID is bound to; '' for one with no body. */
    public ?string $loginRefused = null;

    /** @var list<string> */
    public array $policies = ['default', 'serveros-read'];

    public ?string $expires = '2027-01-15T10:00:00Z';

    /** @var array<string, array{type: string, options: array<string, string>|null}> the mounts the token's policy reaches */
    public array $mounts = ['secret' => ['type' => 'kv', 'options' => ['version' => '2']]];

    /** @var array<string, array<string, mixed>> secrets by API path (secret/data/shop), the keys a read returns */
    public array $secrets = [];

    /** @var array<string, int> newest versions by metadata path (secret/metadata/shop) */
    public array $versions = [];

    /** @var array<string, string> when each secret was made, by metadata path: a new one is a secret deleted and made again */
    public array $created = [];

    /** @var array<string, string> the newest version's deletion_time, by metadata path */
    public array $deleted = [];

    /** @var list<string> metadata paths whose newest version is destroyed */
    public array $destroyed = [];

    /** @var (\Closure(string): void)|null called as a version is read, with its metadata path: something that happens meanwhile */
    public ?\Closure $whileReadingVersion = null;

    /** @var list<string> API paths the token's policy can't read */
    public array $unreadable = [];

    /** @var list<string> API paths where it takes the connection and never answers, so the client times out */
    public array $hanging = [];

    /** How long each call takes, in seconds, by moving the app's clock on: a slow OpenBao without a slow test. */
    public float $takes = 0;

    /** Whether something in front of it drops X-Vault-Wrap-TTL, so a read the panel asked for wrapped answers with the plain secret */
    public bool $dropsWrapHeader = false;

    /** @var list<array{token: string, path: string, ttl: string}> the wrapping tokens handed out */
    public array $wrapped = [];

    /** When OpenBao says a wrapping token was made (wrap_info's creation_time, RFC 3339 with nanoseconds), or null to leave it out */
    public ?string $wrapCreated = '2026-12-06T09:00:00.123456789Z';

    /** @var list<array{method: string, host: string, path: string, token: string|null, namespace: string|null, wrap: string|null, body: array<string, mixed>}> */
    public array $calls = [];

    /** @param  list<string>  $hosts */
    public static function install(array $hosts = ['bao.example.com:8200', '10.0.0.7:8200']): self
    {
        $fake = new self;
        Http::preventStrayRequests();
        $routes = [];
        foreach ($hosts as $host) {
            $routes["{$host}/v1/*"] = fn (Request $request) => $fake->api($request);
        }
        Http::fake($routes);

        return $fake;
    }

    /** @return list<string> */
    public function called(): array
    {
        return array_map(fn (array $call) => $call['method'].' '.$call['path'], $this->calls);
    }

    public function api(Request $request): PromiseInterface
    {
        $url = parse_url($request->url());
        $path = substr((string) ($url['path'] ?? ''), strlen('/v1/'));
        $method = strtoupper($request->method());
        $body = $request->data();
        $token = $request->header('X-Vault-Token')[0] ?? null;
        $this->calls[] = [
            'method' => $method,
            'host' => (string) ($url['host'] ?? ''),
            'path' => $path,
            'query' => (string) ($url['query'] ?? ''),
            'token' => $token,
            'namespace' => $request->header('X-Vault-Namespace')[0] ?? null,
            'wrap' => $request->header('X-Vault-Wrap-TTL')[0] ?? null,
            'body' => is_array($body) ? $body : [],
        ];
        $known = in_array($token, [self::TOKEN, self::LOGIN_TOKEN], true);
        $namespace = end($this->calls)['namespace'];
        if ($this->takes > 0) {
            Carbon::setTestNow(Carbon::now()->addMilliseconds((int) round($this->takes * 1000)));
        }
        if (in_array($path, $this->hanging, true)) {
            return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received', $request->toPsrRequest()));
        }

        return match (true) {
            $this->untrusted => Http::failedConnection('cURL error 60: SSL certificate problem: self-signed certificate (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)')($request),
            $method === 'GET' && $path === 'sys/health' => $this->health((string) ($url['query'] ?? '')),
            $namespace !== null && ! in_array(trim($namespace, '/'), $this->namespaces, true) => Http::response(['errors' => ['namespace not found']], 404),
            $method === 'POST' && $this->approle !== null && $path === 'auth/'.$this->approle.'/login' => $this->login($body),
            ! $known => Http::response(['errors' => ['permission denied']], 403),
            $method === 'GET' && $path === 'auth/token/lookup-self' => Http::response(['data' => ['policies' => $this->policies, 'expire_time' => $this->expires]]),
            $method === 'POST' && $path === 'auth/token/revoke-self' => Http::response(null, 204),
            $method === 'GET' && str_starts_with($path, 'sys/internal/ui/mounts/') => $this->mount(substr($path, strlen('sys/internal/ui/mounts/'))),
            $method === 'GET' && in_array($path, $this->unreadable, true) => Http::response(['errors' => ['1 error occurred:\n\t* permission denied\n\n']], 403),
            $method === 'GET' && isset($this->secrets[$path]) => $this->secret($path, $this->dropsWrapHeader ? null : end($this->calls)['wrap']),
            $method === 'GET' && isset($this->versions[$path]) => $this->version($path),
            default => Http::response(['errors' => ['unsupported path']], 404),
        };
    }

    /** A secret's metadata: its newest version, never a value. */
    private function version(string $path): PromiseInterface
    {
        $newest = ['deletion_time' => $this->deleted[$path] ?? '', 'destroyed' => in_array($path, $this->destroyed, true)];
        $answer = ['data' => ['current_version' => $this->versions[$path], 'created_time' => $this->created[$path] ?? '', 'versions' => [(string) $this->versions[$path] => $newest]]];
        // What happens meanwhile comes after OpenBao answered, so the answer is as it was then.
        if ($this->whileReadingVersion !== null) {
            ($this->whileReadingVersion)($path);
        }

        return Http::response($answer);
    }

    /** A read of a secret: its keys, or, asked for wrapped, only a single-use token for them. */
    private function secret(string $path, ?string $wrapTtl): PromiseInterface
    {
        $data = str_contains($path, '/data/') ? ['data' => $this->secrets[$path], 'metadata' => ['version' => 1]] : $this->secrets[$path];
        if ($wrapTtl === null) {
            return Http::response(['data' => $data]);
        }
        $this->wrapped[] = ['token' => 's.wrap-'.(count($this->wrapped) + 1), 'path' => $path, 'ttl' => $wrapTtl];

        return Http::response(['data' => null, 'wrap_info' => array_filter(['token' => end($this->wrapped)['token'], 'ttl' => (int) $wrapTtl, 'creation_time' => $this->wrapCreated, 'creation_path' => $path], fn (mixed $value) => $value !== null)]);
    }

    /** @param  array<string, mixed>  $body */
    private function login(array $body): PromiseInterface
    {
        if ($this->loginRefused !== null) {
            return Http::response($this->loginRefused === '' ? null : ['errors' => [$this->loginRefused]], 400);
        }
        if (($body['role_id'] ?? null) !== self::ROLE_ID || ($body['secret_id'] ?? null) !== self::SECRET_ID || $this->secretIdUses === 0) {
            return Http::response(['errors' => ['invalid role or secret ID']], 400);
        }
        if ($this->secretIdUses !== null) {
            $this->secretIdUses--;
        }

        return Http::response(['auth' => ['client_token' => self::LOGIN_TOKEN, 'token_policies' => $this->policies, 'policies' => $this->policies, 'lease_duration' => 3600]]);
    }

    /** Like OpenBao, 503 when sealed, 501 when new and 473 on a performance standby, unless the query asks for another code. */
    private function health(string $query): PromiseInterface
    {
        parse_str($query, $asked);
        $status = match (true) {
            ! $this->initialized => (int) ($asked['uninitcode'] ?? 501),
            $this->sealed => (int) ($asked['sealedcode'] ?? 503),
            $this->performanceStandby => ($asked['perfstandbyok'] ?? '') === 'true' ? 200 : (int) ($asked['performancestandbycode'] ?? 473),
            default => 200,
        };

        return Http::response([
            'initialized' => $this->initialized, 'sealed' => $this->sealed, 'standby' => $this->performanceStandby, 'performance_standby' => $this->performanceStandby,
            'version' => '2.4.1', 'cluster_name' => 'bao-prod',
        ], $status);
    }

    /** Like OpenBao, it answers for any path inside a mount, with the mount's own path. */
    private function mount(string $path): PromiseInterface
    {
        foreach ($this->mounts as $mount => $details) {
            if ($path === $mount || str_starts_with($path, $mount.'/')) {
                return Http::response(['data' => [...$details, 'path' => $mount.'/']]);
            }
        }

        return Http::response(['errors' => ['preflight capability check returned 403, please ensure client’s policies grant access to path "'.$path.'/"']], 403);
    }
}
