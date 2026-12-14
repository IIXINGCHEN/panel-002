<?php

use Illuminate\Support\Facades\File;

/**
 * Production installs skip require-dev, so a class the app imports from a package that only
 * arrives as a dev dependency (symfony/yaml came in with laravel/sail) works locally and in CI,
 * then fails with "Class not found" on the live panel.
 *
 * @return list<string> "file: Class (package)" for each import from a dev-only package
 */
function importsFromDevOnlyPackages(string $lockPath): array
{
    $lock = json_decode((string) file_get_contents($lockPath), true, flags: JSON_THROW_ON_ERROR);
    /** @return array<string, string> namespace prefix => package name */
    $prefixes = function (array $packages): array {
        $found = [];
        foreach ($packages as $package) {
            foreach (array_keys($package['autoload']['psr-4'] ?? []) as $prefix) {
                $found[$prefix] = $package['name'];
            }
        }

        return $found;
    };
    // The panel's own namespaces (App\, Database\…) aren't a package's, whatever a package's lock entry says.
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $own = [...$composer['autoload']['psr-4'] ?? [], ...$composer['autoload-dev']['psr-4'] ?? []];
    $devOnly = array_diff_key($prefixes($lock['packages-dev']), $prefixes($lock['packages']), $own);

    $found = [];
    foreach (File::allFiles(app_path()) as $file) {
        preg_match_all('/^use\s+(?!function\s|const\s)([A-Za-z0-9_\\\\]+)/m', $file->getContents(), $matches);
        foreach ($matches[1] as $class) {
            foreach ($devOnly as $prefix => $package) {
                if (str_starts_with($class.'\\', $prefix)) {
                    $found[] = "{$file->getRelativePathname()}: {$class} ({$package})";
                }
            }
        }
    }

    return $found;
}

test('the app only imports classes from packages a production install has', function () {
    expect(importsFromDevOnlyPackages(base_path('composer.lock')))->toBe([]);
});
