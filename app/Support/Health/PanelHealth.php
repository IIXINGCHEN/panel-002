<?php

namespace App\Support\Health;

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Edition;
use App\Support\Heartbeat;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * @phpstan-type Certificate array{status: 'ok'|'expiring'|'expired'|'local'|'cloudflare'|'plain'|'unreachable', host: string, expiresAt: string|null, daysLeft: int|null, issuer: string|null, checkedAt: string}
 * @phpstan-type Gateway array{status: 'ok'|'expiring'|'expired'|'local'|'unreachable'|'mismatch', host: string, expiresAt: string|null, daysLeft: int|null, issuer: string|null, checkedAt: string}
 */
final class PanelHealth
{
    public const CERTIFICATE = 'panel-health:certificate';

    public const TUNNEL = 'panel-health:tunnel';

    public const WARN_DAYS = 14;

    /**
     * @return Certificate
     */
    public static function certificate(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CERTIFICATE);
        }

        /** @var Certificate */
        return Cache::remember(self::CERTIFICATE, now()->addHour(), fn () => self::checkCertificate((string) config('app.url')));
    }

    /** @return ($fresh is true ? Gateway|null : Gateway|array{status: 'pending'}|null) */
    public static function gateway(bool $fresh = false): ?array
    {
        if (! config('daemon.install_ready')) {
            return null;
        }
        $address = config('daemon.gateway_host') ?: parse_url((string) config('app.url'), PHP_URL_HOST);
        $key = 'panel-health:gateway:'.sha1($address.'|'.config('daemon.gateway_probe_host'));
        if (! $fresh) {
            return Cache::get($key, ['status' => 'pending']);
        }

        $result = self::checkCertificate('tls://'.$address, gateway: true);
        // Keep the last result available while the next hourly check runs.
        Cache::put($key, $result, now()->addHours(2));

        return $result;
    }

    /** @return array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string}|null */
    public static function tunnel(bool $fresh = false): ?array
    {
        if (! self::behindTunnel()) {
            return null;
        }
        if ($fresh) {
            Cache::forget(self::TUNNEL);
        }

        /** @var array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string} */
        return Cache::remember(self::TUNNEL, now()->addMinute(), self::checkTunnel(...));
    }

    /** @return array<string, mixed> */
    public static function props(): array
    {
        $host = self::host();
        // A stopped scheduler cannot run its own hourly check.
        if (! request()->prefetch() && $host['scheduler'] !== null && ! $host['scheduler']['ok']) {
            self::warnAdmins('panel.scheduler_stopped');
        }

        return ['certificate' => self::certificate(), 'gateway' => self::gateway(), 'tunnel' => self::tunnel(), ...$host];
    }

    /** @return array{disk: array{percent: int|null, low: bool}, scheduler: array{ok: bool, last_run: string|null}|null, worker: array{ok: bool, last_run: string|null}|null} */
    public static function host(): array
    {
        $percent = app(PanelDisk::class)->usedPercent();
        $scheduler = Heartbeat::Scheduler->monitoredStatus();

        return [
            'disk' => ['percent' => $percent, 'low' => $percent !== null && $percent >= MachineWatcher::DISK_ALERT],
            'scheduler' => $scheduler,
            'worker' => ($scheduler['ok'] ?? false) ? Heartbeat::Worker->monitoredStatus() : null,
        ];
    }

    /** @param array<string, mixed> $meta */
    public static function warnAdmins(string $action, ?string $subject = null, array $meta = []): void
    {
        $key = "panel-health:{$action}-warned";
        Cache::lock($key.':writing', 60)->get(function () use ($key, $action, $subject, $meta) {
            $admins = User::query()->where('is_admin', true)->pluck('id')->push(Edition::installer())->filter()->unique();
            foreach (Workspace::query()->whereIn('owner_id', $admins)->get() as $workspace) {
                $delivery = $key.':'.$workspace->id;
                if (! Cache::has($delivery) && Activity::system($workspace, $action, $subject, meta: $meta) !== null) {
                    Cache::put($delivery, true, now()->addDay());
                }
            }
        });
    }

    public static function behindTunnel(): bool
    {
        return config('serveros.tunnel') === 'cloudflare';
    }

    /** @return ($gateway is true ? Gateway : Certificate) */
    private static function checkCertificate(string $url, bool $gateway = false): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?? 443);
        $result = ['host' => $gateway ? "{$host}:{$port}" : $host, 'expiresAt' => null, 'daysLeft' => null, 'issuer' => null, 'checkedAt' => now()->toIso8601String()];

        // Behind a tunnel Cloudflare serves HTTPS and renews it; the panel
        // only has its own local certificate for the tunnel's side.
        if (! $gateway && self::behindTunnel()) {
            return ['status' => 'cloudflare', ...$result];
        }
        if (! $gateway && (parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '')) {
            return ['status' => 'plain', ...$result];
        }

        // Compose aliases the panel name to the web container. Reach the
        // published gateway port on the Docker host, keeping the name for SNI.
        $connectHost = $gateway ? (config('daemon.gateway_probe_host') ?: null) : null;
        $cert = $host === '' ? null : app(TlsCertificates::class)->fetch($host, $port, $connectHost);
        if ($cert === null) {
            return ['status' => 'unreachable', ...$result];
        }

        $seconds = $cert['expiresAt'] - now()->getTimestamp();
        $status = match (true) {
            $gateway && ! $cert['matchesHost'] => 'mismatch',
            // Caddy's own authority (local installs) issues certificates for
            // hours at a time and renews them itself.
            (! $gateway || $seconds > 0) && str_contains((string) $cert['issuer'], 'Caddy Local Authority') => 'local',
            $seconds <= 0 => 'expired',
            $seconds < self::WARN_DAYS * 86400 => 'expiring',
            default => 'ok',
        };

        return [
            ...$result,
            'status' => $status,
            'expiresAt' => now()->setTimestamp($cert['expiresAt'])->toIso8601String(),
            'daysLeft' => max(0, intdiv($seconds, 86400)),
            'issuer' => $cert['issuer'],
        ];
    }

    /** @return array{status: 'connected'|'down'|'unknown', connections: int|null, checkedAt: string} */
    private static function checkTunnel(): array
    {
        $checkedAt = now()->toIso8601String();
        try {
            // cloudflared's metrics server: 200 once it has a connection to
            // Cloudflare, 503 while it has none.
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()->get((string) config('serveros.tunnel_ready_url'));
        } catch (ConnectionException) {
            return ['status' => 'unknown', 'connections' => null, 'checkedAt' => $checkedAt];
        }
        $connections = $response->json('readyConnections');
        if (! is_int($connections) || ! in_array($response->status(), [200, 503], true)) {
            return ['status' => 'unknown', 'connections' => null, 'checkedAt' => $checkedAt];
        }

        return ['status' => $response->ok() && $connections > 0 ? 'connected' : 'down', 'connections' => $connections, 'checkedAt' => $checkedAt];
    }
}
