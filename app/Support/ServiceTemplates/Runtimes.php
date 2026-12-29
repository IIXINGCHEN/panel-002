<?php

namespace App\Support\ServiceTemplates;

use Illuminate\Validation\Rule;

/**
 * The languages app templates build on, and the versions of each someone can
 * pick: in the deploy dialog, and later in the app's build settings. A
 * template's Dockerfile names its default; picking another changes the image
 * tags in its FROM lines. Each version here has every image the templates use.
 */
final class Runtimes
{
    /**
     * versions: newest first, with the day its security updates end.
     * image: what comes before (and after) the version in an image's name.
     * railpack: the setting Railpack reads it from, and its name for the language.
     *
     * @var array<string, array{label: string, default: string, versions: array<array-key, string|null>, image: string, railpack: array{0: string, 1: string}|null}>
     */
    private const array ALL = [
        'php' => [
            'label' => 'PHP',
            'default' => '8.5',
            'versions' => ['8.6' => '2030-12-31', '8.5' => '2029-12-31', '8.4' => '2028-12-31', '8.3' => '2027-12-31', '8.2' => '2026-12-31', '8.1' => '2025-12-31', '8.0' => '2023-11-26', '7.4' => '2022-11-28'],
            'image' => '#(?:^|[\s/])php:\K\d+\.\d+(?=-)#',
            // Railpack reads PHP's version from composer.json only.
            'railpack' => null,
        ],
        'node' => [
            'label' => 'Node.js',
            'default' => '24',
            'versions' => ['26' => '2029-04-30', '24' => '2028-04-30', '22' => '2027-04-30', '20' => '2026-04-30', '18' => '2025-04-30'],
            'image' => '#(?:^|\s)node:\K\d+(?=-)#',
            'railpack' => ['RAILPACK_NODE_VERSION', 'Node.js'],
        ],
        'python' => [
            'label' => 'Python',
            'default' => '3.13',
            'versions' => ['3.15' => '2031-10-31', '3.14' => '2030-10-31', '3.13' => '2029-10-31', '3.12' => '2028-10-31', '3.11' => '2027-10-31', '3.10' => '2026-10-01'],
            'image' => '#(?:^|\s)python:\K\d+\.\d+(?=-)#',
            'railpack' => ['RAILPACK_PYTHON_VERSION', 'Python'],
        ],
        'ruby' => [
            'label' => 'Ruby',
            'default' => '3.4',
            'versions' => ['4.0' => '2029-03-31', '3.4' => '2028-03-31', '3.3' => '2027-03-31', '3.2' => '2026-04-01'],
            'image' => '#(?:^|\s)ruby:\K\d+\.\d+(?=[-\s]|$)#',
            'railpack' => ['RAILPACK_RUBY_VERSION', 'Ruby'],
        ],
        'go' => [
            'label' => 'Go',
            'default' => '1.27',
            'versions' => ['1.27' => null, '1.26' => null, '1.25' => '2026-08-19', '1.24' => '2026-02-10'],
            'image' => '#(?:^|\s)golang:\K\d+\.\d+(?=-)#',
            'railpack' => ['RAILPACK_GO_VERSION', 'Go'],
        ],
        'java' => [
            'label' => 'Java',
            'default' => '21',
            'versions' => ['25' => null, '21' => null, '17' => null],
            'image' => '#(?:eclipse-temurin[:-]|gradle:\d+-jdk)\K\d+#',
            'railpack' => ['RAILPACK_JDK_VERSION', 'Java'],
        ],
        'dotnet' => [
            'label' => '.NET',
            'default' => '10.0',
            'versions' => ['10.0' => '2028-11-14', '9.0' => '2026-11-10', '8.0' => '2026-11-10'],
            'image' => '#dotnet/(?:sdk|aspnet):\K\d+\.\d+#',
            'railpack' => null,
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function label(string $key): string
    {
        return self::ALL[$key]['label'];
    }

    public static function default(string $key): string
    {
        return self::ALL[$key]['default'];
    }

    /** @return list<string> newest first */
    public static function versions(string $key): array
    {
        return array_map('strval', array_keys(self::ALL[$key]['versions']));
    }

    /**
     * Rules for versions picked by language, like {"php": "8.4", "node": "22"}.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $field): array
    {
        $rules = [$field => ['sometimes', 'nullable', 'array:'.implode(',', self::keys())]];
        foreach (self::keys() as $key) {
            $rules["{$field}.{$key}"] = ['sometimes', 'nullable', 'string', Rule::in(self::versions($key))];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(string $field): array
    {
        $messages = [];
        foreach (self::keys() as $key) {
            $messages["{$field}.{$key}.in"] = 'Pick '.self::label($key).' '.implode(', ', self::versions($key)).'.';
        }

        return $messages;
    }

    /**
     * The languages a template's own Dockerfile builds on, and the version of each.
     *
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public static function in(array $files): array
    {
        $found = [];
        foreach (self::ALL as $key => $runtime) {
            foreach ($files as $name => $file) {
                if (! self::isTemplates((string) $name)) {
                    continue;
                }
                foreach (self::fromLines($file) as $line) {
                    if (preg_match($runtime['image'], $line, $m) === 1) {
                        $found[$key] = $m[0];
                        break 2;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The files with their images on these versions.
     *
     * @param  array<string, string>  $files
     * @param  array<string, string>  $versions
     * @return array<string, string>
     */
    public static function apply(array $files, array $versions): array
    {
        foreach ($files as $name => $file) {
            if (! self::isTemplates((string) $name)) {
                continue;
            }
            $files[$name] = (string) preg_replace_callback('/^FROM .*$/m', function (array $m) use ($versions): string {
                $line = $m[0];
                foreach ($versions as $key => $version) {
                    if (! isset(self::ALL[$key]) || ! in_array($version, self::versions($key), true)) {
                        continue;
                    }
                    $line = (string) preg_replace(self::ALL[$key]['image'], $version, $line);
                    // Gradle 8 can't run on Java 25.
                    if ($key === 'java' && (int) $version >= 25) {
                        $line = str_replace(' gradle:8-', ' gradle:9-', $line);
                    }
                }

                return $line;
            }, $file);
        }

        return $files;
    }

    /**
     * For a picker: each language with its versions, on the one it has now.
     *
     * @param  array<string, string>  $versions
     * @return list<array{key: string, label: string, version: string, versions: list<array{value: string, ended: bool}>}>
     */
    public static function props(array $versions): array
    {
        return array_map(function (string $key, string $version): array {
            $all = self::versions($key);

            return [
                'key' => $key,
                'label' => self::label($key),
                'version' => $version,
                // One from an earlier template stays pickable, so opening the page changes nothing.
                'versions' => array_map(fn (string $v) => ['value' => $v, 'ended' => self::ended($key, $v)], in_array($version, $all, true) || $version === '' ? $all : [$version, ...$all]),
            ];
        }, array_keys($versions), $versions);
    }

    /**
     * What Railpack can be told, for the dialog: it works the version out
     * itself unless one is picked. `language` is Railpack's name for it.
     *
     * @return list<array{key: string, label: string, version: string, language: string, versions: list<array{value: string, ended: bool}>}>
     */
    public static function railpackProps(): array
    {
        $keys = array_keys(array_filter(self::ALL, fn (array $runtime) => $runtime['railpack'] !== null));

        return array_map(
            fn (array $props) => [...$props, 'language' => self::ALL[$props['key']]['railpack'][1] ?? ''],
            self::props(array_fill_keys($keys, '')),
        );
    }

    /**
     * Versions picked for an app Railpack builds, as the settings it reads them from.
     *
     * @param  array<string, mixed>  $versions
     * @return array<string, string>
     */
    public static function railpackEnv(array $versions): array
    {
        $env = [];
        foreach ($versions as $key => $version) {
            $name = self::ALL[$key]['railpack'][0] ?? null;
            if ($name !== null && is_string($version) && in_array($version, self::versions((string) $key), true)) {
                $env[$name] = $version;
            }
        }

        return $env;
    }

    /** No more security updates. */
    private static function ended(string $key, string $version): bool
    {
        $end = self::ALL[$key]['versions'][$version] ?? null;

        return $end !== null && now()->toDateString() > $end;
    }

    /** Only ServerOS's own Dockerfile: never one from the repository. */
    private static function isTemplates(string $name): bool
    {
        return str_starts_with($name, '.serveros/') && str_ends_with($name, 'Dockerfile');
    }

    /** @return list<string> */
    private static function fromLines(string $file): array
    {
        preg_match_all('/^FROM .*$/m', $file, $m);

        return $m[0];
    }
}
