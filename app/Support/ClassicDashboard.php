<?php

namespace App\Support;

use App\Models\User;
use App\Support\Extensions\Extensions;
use Illuminate\Support\Facades\Vite;

/**
 * The classic dashboard: the one everyone had until 29 December 2026. It's a frozen build of the
 * frontend as it was that day (the classic-dashboard branch), kept in public/build-classic beside
 * the panel's own, so it can't change as the new one does. An install without that folder shows
 * the new dashboard instead. It goes on 31 March 2027: delete this class and what calls it.
 */
final class ClassicDashboard
{
    public const string DESIGN = 'classic';

    public const string BUILD = 'build-classic';

    public static function available(): bool
    {
        return is_file(self::manifest());
    }

    public static function chosenBy(?User $user): bool
    {
        return $user?->dashboard_design === self::DESIGN && self::available();
    }

    /** What tells an open page that the build it runs isn't the one this person has now. */
    public static function version(): string
    {
        return 'classic-'.hash_file('xxh128', self::manifest());
    }

    /** Loads this page from the frozen build when they chose it and the build has the page. */
    public static function serve(?User $user, string $component): bool
    {
        if (preg_match('#^workspaces?/#', $component) !== 1 || ! self::chosenBy($user)) {
            return false;
        }

        $pages = json_decode((string) file_get_contents(self::manifest()), true);
        if (! isset($pages[Extensions::pageEntry($component, 'pages', 'vue')])) {
            return false;
        }

        // The dev server only has the new dashboard's files.
        Vite::useBuildDirectory(self::BUILD)->useHotFile(storage_path('framework/vite-classic.hot'));

        return true;
    }

    private static function manifest(): string
    {
        return public_path(self::BUILD.'/manifest.json');
    }
}
