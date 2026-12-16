<?php

namespace App\Support\SupportBundle;

use App\Support\Edition;
use App\Support\Heartbeat;
use App\Support\Updates\PanelUpdates;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * A zip a self-hoster can attach to a support request: versions, drivers,
 * a few cheap health checks and the end of the log, with secrets removed.
 */
final class SupportBundle
{
    public const int LOG_LINES = 500;

    // Read at most this much from the end of the log, so a huge log stays cheap.
    private const int LOG_BYTES = 1_048_576;

    private const int LINE_CHARS = 4_000;

    public function __construct(private readonly Redactor $redactor) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return $this->redactor->array([
            'generated_at' => now()->toIso8601String(),
            'panel' => [
                'version' => PanelUpdates::current(),
                'latest_known' => PanelUpdates::lastCheck()['release']['version'] ?? null,
                'edition' => Edition::selfHosted() ? 'self-hosted' : 'cloud',
                'docker' => (bool) config('serveros.install.docker'),
                'env' => (string) config('app.env'),
                'debug' => (bool) config('app.debug'),
                'url' => (string) config('app.url'),
                'timezone' => (string) config('app.timezone'),
            ],
            'runtime' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'os' => PHP_OS_FAMILY.' '.php_uname('r'),
                'extensions' => get_loaded_extensions(),
            ],
            'drivers' => [
                'database' => (string) config('database.default'),
                'queue' => (string) config('queue.default'),
                'mail' => (string) config('mail.default'),
                'cache' => (string) config('cache.default'),
                'sessions' => (string) config('session.driver'),
                'logging' => (string) config('logging.default'),
                'filesystem' => (string) config('filesystems.default'),
            ],
            'health' => [
                'database' => $this->database(),
                'scheduler' => Heartbeat::Scheduler->status(),
                'queue' => $this->queue(),
                'disk' => $this->disk(),
                'storage' => $this->storage(),
                'gateway' => $this->gateway(),
            ],
        ]);
    }

    /** @return list<string> */
    public function logTail(int $lines = self::LOG_LINES): array
    {
        $path = $this->logPath();
        if ($path === null) {
            return [];
        }

        $size = (int) filesize($path);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        $offset = max(0, $size - self::LOG_BYTES);
        fseek($handle, $offset);
        $chunk = (string) stream_get_contents($handle);
        fclose($handle);

        $all = preg_split('/\r\n|\n|\r/', rtrim($chunk, "\r\n")) ?: [];
        if ($offset > 0) {
            array_shift($all); // the first line was cut in half
        }

        $tail = array_map(fn (string $line) => mb_strimwidth($line, 0, self::LINE_CHARS, '…'), array_slice($all, -$lines));

        // Redact the tail as one text, so a secret spread over lines (a private key) goes whole.
        return explode("\n", $this->redactor->text(implode("\n", $tail)));
    }

    /** Writes the bundle to a temporary zip and returns its path. */
    public function zip(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'serveros-support');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not write the support bundle.');
        }
        $zip->addFromString('summary.json', (string) json_encode($this->summary(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $log = $this->logTail();
        $zip->addFromString('laravel.log', $log === [] ? "No log yet.\n" : implode("\n", $log)."\n");
        $zip->addFromString('README.txt', "ServerOS support bundle.\nPasswords, keys, tokens and cookies are replaced with ".Redactor::MASK.". Check the files before you share them.\n");
        $zip->close();

        return $path;
    }

    private function logPath(): ?string
    {
        $path = (string) config('logging.channels.single.path', storage_path('logs/laravel.log'));
        if (is_file($path) && is_readable($path)) {
            return $path;
        }
        // The daily channel writes laravel-YYYY-MM-DD.log next to it.
        $daily = glob(dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'-*.log') ?: [];
        rsort($daily);

        return $daily[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function database(): array
    {
        try {
            $started = hrtime(true);
            DB::select('select 1');
            $pdo = DB::connection()->getPdo();

            return [
                'ok' => true,
                'driver' => DB::connection()->getDriverName(),
                'server' => rescue(fn () => (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), null, false),
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'driver' => (string) config('database.default'), 'error' => $e->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    private function queue(): array
    {
        $count = fn (string $table) => rescue(fn () => Schema::hasTable($table) ? DB::table($table)->count() : null, null, false);

        return [
            'driver' => (string) config('queue.default'),
            'waiting' => config('queue.default') === 'database' ? $count('jobs') : null,
            'failed' => $count('failed_jobs'),
            'last_run' => 'not tracked',
        ];
    }

    /** @return array<string, mixed> */
    private function disk(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());

        return [
            'free_bytes' => $free === false ? null : (int) $free,
            'total_bytes' => $total === false ? null : (int) $total,
            'free_percent' => $free === false || ! $total ? null : round($free / $total * 100, 1),
        ];
    }

    /** @return array<string, bool> */
    private function storage(): array
    {
        $folders = [];
        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $folder) {
            $folders[$folder] = is_dir(base_path($folder)) && is_writable(base_path($folder));
        }

        return $folders;
    }

    /** @return array<string, mixed> */
    private function gateway(): array
    {
        $base = config('daemon.gateway_internal_url');
        if (! is_string($base) || $base === '') {
            return ['configured' => false];
        }

        try {
            // Any answer means the panel can reach it; the root path needs no secret.
            $status = Http::timeout(3)->connectTimeout(2)->get(rtrim($base, '/').'/')->status();

            return ['configured' => true, 'url' => $base, 'reachable' => true, 'status' => $status];
        } catch (ConnectionException $e) {
            return ['configured' => true, 'url' => $base, 'reachable' => false, 'error' => $e->getMessage()];
        }
    }
}
