<?php

namespace App\Support\Projects;

use App\Support\Integrations\PinnedAddress;
use DOMDocument;
use DOMElement;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Throwable;

/**
 * A site's own icon, asked from the site itself and never from a favicon
 * service. Someone typed the domain, and the page says where to go next, so
 * every request, redirects included, goes through PinnedAddress.
 */
final class SiteFavicon
{
    private const string USER_AGENT = 'ServerOS/1.0 (+https://serveros.com)';

    private const int PAGE_BYTES = 2 * 1024 * 1024;

    private const int ICON_BYTES = 512 * 1024;

    private const int MAX_PIXELS = 1024;

    private const int REDIRECTS = 3;

    private const int CANDIDATES = 4;

    /** All requests for one site together, in seconds. */
    private const int BUDGET = 25;

    /** The largest it's shown is 22px, on a 2x screen. */
    private const int SHARP = 44;

    private const array TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif', IMAGETYPE_ICO => 'ico'];

    private float $deadline = 0;

    /**
     * Null when the site answers and has no icon ServerOS can show.
     *
     * @return array{bytes: string, extension: string}|null
     *
     * @throws RuntimeException when the site, or an icon it may have, can't be reached
     */
    public function find(string $host): ?array
    {
        $this->deadline = microtime(true) + self::BUDGET;
        $home = "https://{$host}/";
        $page = $this->get($home, self::PAGE_BYTES, 'text/html', $host);
        $links = $page === null ? [] : self::links($page['body'], $page['url']);

        $failed = null;
        foreach ([...array_slice($links, 0, self::CANDIDATES), $home.'favicon.ico'] as $url) {
            try {
                $bytes = str_starts_with($url, 'data:') ? self::inline($url) : $this->get($url, self::ICON_BYTES, 'image/*')['body'] ?? '';
            } catch (RuntimeException $e) {
                $failed = $e;

                continue;
            }
            $extension = self::extension($bytes);
            if ($extension !== null) {
                return ['bytes' => $bytes, 'extension' => $extension];
            }
        }
        if ($failed !== null) {
            throw $failed;
        }

        return null;
    }

    /**
     * The page's icon links, the best for a small sharp icon first.
     *
     * @return list<string>
     */
    public static function links(string $html, string $page): array
    {
        if (trim($html) === '') {
            return [];
        }
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $document->loadHTML($html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        $base = $document->getElementsByTagName('base')->item(0);
        $base = self::resolve($page, $base instanceof DOMElement ? $base->getAttribute('href') : '') ?? $page;

        $found = [];
        foreach ($document->getElementsByTagName('link') as $link) {
            $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
            $touch = array_intersect($rel, ['apple-touch-icon', 'apple-touch-icon-precomposed']) !== [];
            $href = trim($link->getAttribute('href'));
            if ($href === '' || (! $touch && ! in_array('icon', $rel, true))) {
                continue;
            }
            $url = str_starts_with(strtolower($href), 'data:') ? 'data:'.substr($href, 5) : self::resolve($base, $href);
            if ($url !== null) {
                // The one for dark browsers comes last: the page's normal icon is the one people know.
                $dark = str_contains(strtolower($link->getAttribute('media')), 'dark') ? 10000 : 0;
                $found[$url] ??= $dark + self::rank($link, $url, $touch);
            }
        }
        asort($found);

        return array_map(strval(...), array_keys($found));
    }

    /** Lower is better: an SVG, the smallest that's still sharp, one that doesn't say its size, then the largest of the small ones. */
    private static function rank(DOMElement $link, string $url, bool $touch): int
    {
        $svg = str_contains(strtolower($link->getAttribute('type')), 'svg')
            || str_starts_with($url, 'data:image/svg')
            || str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.svg');
        if ($svg) {
            return 0;
        }
        preg_match_all('/(\d+)x\d+/i', $link->getAttribute('sizes'), $sizes);
        $size = $sizes[1] === [] ? ($touch ? 180 : null) : min(4000, max(array_map(intval(...), $sizes[1])));

        return match (true) {
            $size === null => 5000,
            $size >= self::SHARP => $size,
            default => 6000 - $size,
        };
    }

    /**
     * What $url answers, or null when it isn't a success. With $site, a
     * redirect may only stay on that site: another one's icon isn't this
     * project's.
     *
     * @return array{url: string, body: string}|null
     *
     * @throws RuntimeException
     */
    private function get(string $url, int $max, string $accept, ?string $site = null): ?array
    {
        for ($hop = 0; $hop <= self::REDIRECTS; $hop++) {
            try {
                $response = $this->request($url, $max, $accept);
            } catch (OverflowException) {
                return null;
            }
            if ($response->serverError()) {
                throw new RuntimeException("{$url} answered {$response->status()}.");
            }
            if (! $response->redirect()) {
                return $response->successful() ? ['url' => $url, 'body' => $response->body()] : null;
            }
            $url = self::resolve($url, $response->header('Location'));
            if ($url === null || ($site !== null && ! self::sameSite($site, (string) parse_url($url, PHP_URL_HOST)))) {
                return null;
            }
        }

        return null;
    }

    /** @throws RuntimeException */
    private function request(string $url, int $max, string $accept): Response
    {
        $parts = parse_url($url);
        $left = $this->deadline - microtime(true);
        // Only the usual ports, and plain names: curl has to look up exactly what was checked.
        if (! is_array($parts) || isset($parts['port']) || isset($parts['user']) || $left < 1
            || preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $parts['host'] ?? '') !== 1) {
            throw new RuntimeException("ServerOS doesn’t ask {$url}.");
        }
        $tooBig = false;

        try {
            $response = Http::connectTimeout(5)
                ->timeout((int) min(8, $left))
                ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => $accept])
                ->withOptions([
                    ...PinnedAddress::options($url),
                    // Not unpacked, so a small answer can't grow past the limit.
                    'decode_content' => false,
                    'progress' => function (int $total, int $downloaded) use ($max, &$tooBig): void {
                        if ($total > $max || $downloaded > $max) {
                            $tooBig = true;
                            throw new OverflowException;
                        }
                    },
                ])
                ->get($url);
        } catch (Throwable $e) {
            // Guzzle wraps what the progress callback throws.
            throw $tooBig ? new OverflowException("{$url} is too big.") : new RuntimeException($e->getMessage(), previous: $e);
        }
        if (strlen($response->body()) > $max) {
            throw new OverflowException("{$url} is too big.");
        }

        return $response;
    }

    private static function resolve(string $base, string $to): ?string
    {
        try {
            $url = UriResolver::resolve(new Uri($base), new Uri(trim($to)))->withFragment('');
        } catch (InvalidArgumentException) {
            return null;
        }

        return in_array($url->getScheme(), ['http', 'https'], true) ? (string) $url : null;
    }

    private static function sameSite(string $site, string $host): bool
    {
        return $site === $host || str_ends_with($host, '.'.$site) || str_ends_with($site, '.'.$host);
    }

    private static function inline(string $url): string
    {
        [$head, $data] = [...explode(',', $url, 2), ''];
        $data = rawurldecode($data);
        $data = str_ends_with(strtolower($head), ';base64') ? (string) base64_decode($data, true) : $data;

        return strlen($data) > self::ICON_BYTES ? '' : $data;
    }

    /** By what's in the file, whatever the site calls it. */
    private static function extension(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if ($info !== false && isset(self::TYPES[$info[2]])) {
            return min($info[0], $info[1]) > 1 && max($info[0], $info[1]) <= self::MAX_PIXELS ? self::TYPES[$info[2]] : null;
        }

        return self::isSvg($bytes) ? 'svg' : null;
    }

    private static function isSvg(string $bytes): bool
    {
        if (! str_contains($bytes, '<svg') || stripos($bytes, '<!ENTITY') !== false) {
            return false;
        }
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $loaded = $document->loadXML(trim($bytes), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $loaded && $document->documentElement?->localName === 'svg'
            && $document->documentElement->namespaceURI === 'http://www.w3.org/2000/svg';
    }
}
