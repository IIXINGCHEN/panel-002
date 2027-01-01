<?php

namespace App\Support\Updates;

use App\Models\DaemonRelease;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * What each daemon release changed, read from its notes on GitHub so a person
 * can see it before they install one. Fetched on a schedule and kept: a page
 * never waits on GitHub, and a panel that can't reach it only links there.
 *
 * @phpstan-type DaemonNote array{version: string, url: string|null, publishedAt: string|null, intro: string|null, changes: list<string>, security: bool}
 */
final class DaemonNotes
{
    public const CACHE = 'daemon-release-notes';

    /** The most releases one update lists. */
    private const LISTED = 15;

    /** Whether GitHub answered. What was kept before stays when it doesn't. */
    public static function refresh(): bool
    {
        $feed = (string) config('daemon.notes_feed_url');
        if (! filter_var($feed, FILTER_VALIDATE_URL)) {
            return true;
        }
        try {
            $response = Http::timeout(10)->connectTimeout(5)->acceptJson()
                ->withUserAgent('ServerOS/'.PanelUpdates::current())
                ->get($feed);
        } catch (ConnectionException) {
            return false;
        }
        $data = $response->successful() ? $response->json() : null;
        if (! is_array($data) || ! array_is_list($data)) {
            return false;
        }

        $notes = [];
        foreach ($data as $item) {
            $version = $item['tag_name'] ?? null;
            if (! is_string($version) || ! empty($item['draft']) || preg_match('/^v\d+\.\d+\.\d+(?:-[0-9A-Za-z.\-]+)?$/D', $version) !== 1 || strlen($version) > 40) {
                continue;
            }
            $url = $item['html_url'] ?? null;
            $notes[$version] = [
                'version' => $version,
                'url' => is_string($url) && str_starts_with($url, 'https://github.com/') ? $url : null,
                'publishedAt' => is_string($item['published_at'] ?? null) ? $item['published_at'] : null,
                ...ReleaseNotes::changes(is_string($item['body'] ?? null) ? $item['body'] : ''),
            ];
        }
        uksort($notes, fn (string $a, string $b): int => DaemonRelease::compare($b, $a));
        Cache::forever(self::CACHE, array_values($notes));

        return true;
    }

    /**
     * Every release after the one a machine runs, up to the one it would
     * install, newest first. Only that one when the machine's isn't known, or
     * when the update is a step back.
     *
     * @return list<DaemonNote>
     */
    public static function between(?string $from, string $to): array
    {
        $since = $from !== null && preg_match('/^v?\d+\.\d+\.\d+/', $from) === 1 && DaemonRelease::compare($to, $from) > 0 ? $from : null;

        return array_slice(array_values(array_filter(self::all(), fn (array $note) => $since === null
            ? ltrim($note['version'], 'v') === ltrim($to, 'v')
            : DaemonRelease::compare($note['version'], $since) > 0 && DaemonRelease::compare($note['version'], $to) <= 0,
        )), 0, self::LISTED);
    }

    /** @return list<DaemonNote> */
    public static function latest(int $limit): array
    {
        return array_slice(self::all(), 0, $limit);
    }

    /** @return list<DaemonNote> */
    private static function all(): array
    {
        $notes = Cache::get(self::CACHE);

        return is_array($notes) ? array_values($notes) : [];
    }
}
