<?php

namespace App\Support;

use App\Models\AppInstall;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class InstallPing
{
    public const string DEFAULT_URL = 'https://serveros.com/api/installs/ping';

    public const array FIELDS = ['install_id', 'version', 'edition', 'licensed', 'workspaces', 'users', 'machines', 'active_machines', 'apps'];

    public const array PACKAGE_FIELDS = ['licensed'];

    public static function enabled(): bool
    {
        return Edition::selfHosted() && (bool) config('serveros.telemetry.enabled', true);
    }

    public static function url(): string
    {
        return (string) (config('serveros.telemetry.url') ?: self::DEFAULT_URL);
    }

    public static function installId(): string
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);

        return (string) DB::table('install_identity')->where('id', 1)->value('install_id');
    }

    public static function dailyAt(): string
    {
        try {
            $seed = (string) DB::table('install_identity')->where('id', 1)->value('install_id');
        } catch (Throwable) {
            $seed = '';
        }
        $seed = $seed !== '' ? $seed : (string) config('app.key');

        $minute = hexdec(substr(hash('sha256', $seed), 0, 8)) % 1440;

        return sprintf('%02d:%02d', intdiv((int) $minute, 60), $minute % 60);
    }

    public static function version(): string
    {
        $file = (string) config('serveros.updates.version_file', base_path('VERSION'));
        $version = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $version !== '' ? Str::limit($version, 40, '') : 'dev';
    }

    // Every machine on the install, across its workspaces.
    public static function machines(): int
    {
        return Machine::query()->count();
    }

    /** @return array<string, int> */
    public static function apps(): array
    {
        $catalog = app(ServiceTemplateCatalog::class)->all();

        return AppInstall::query()
            ->selectRaw('template, count(*) as installs')
            ->groupBy('template')
            ->orderBy('template')
            ->pluck('installs', 'template')
            ->filter(fn (mixed $installs, string $template) => array_key_exists($template, $catalog))
            ->map(fn (mixed $installs) => (int) $installs)
            ->all();
    }

    /** @return array<string, string|int|bool|array<string, int>> */
    public static function payload(): array
    {
        return [
            'install_id' => self::installId(),
            'version' => self::version(),
            'edition' => (string) config('serveros.edition'),
            'licensed' => false,
            'workspaces' => Workspace::query()->count(),
            'users' => User::query()->count(),
            'machines' => self::machines(),
            'active_machines' => Machine::query()->where('last_seen_at', '>=', now()->subDays(7))->count(),
            'apps' => self::apps(),
            ...app(Extensions::class)->installStats(),
        ];
    }

    public static function send(): ?string
    {
        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withUserAgent('ServerOS install ping')
                ->acceptJson()
                ->asJson()
                ->post(self::url(), self::payload());

            if ($response->successful()) {
                return null;
            }

            $error = self::url()." answered {$response->status()}.";
        } catch (Throwable $e) {
            $error = "Couldn't send it: {$e->getMessage()}";
        }

        logger()->warning("Install ping: {$error}");

        return $error;
    }
}
