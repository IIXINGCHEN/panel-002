<?php

namespace App\Sso;

use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

final class SsoHttp
{
    private const int MAX_REDIRECTS = 3;

    public const int MAX_BYTES = 1_048_576;

    public static function problemWith(string $url): ?string
    {
        try {
            self::target($url);
        } catch (SsoException $e) {
            return $e->getMessage();
        }

        return null;
    }

    // For addresses a browser is sent to: a redirect, a form action. Anything but a plain web address is refused.
    public static function isBrowserSafe(?string $url): bool
    {
        if ($url === null || $url === '' || preg_match('/[\x00-\x20<>"\'`\\\\\x7f]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        return is_array($parts) && ($parts['host'] ?? '') !== ''
            && ($scheme === 'https' || ($scheme === 'http' && config('sso.allow_insecure_urls')));
    }

    /** @return array{host: string, port: int, ip: string}|null */
    public static function target(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! in_array($scheme, ['https', 'http'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new SsoException('That doesn’t look like a web address.');
        }
        if (config('sso.allow_insecure_urls')) {
            return null;
        }
        if ($scheme !== 'https') {
            throw new SsoException('It needs to be an https:// address.');
        }

        $addresses = app(SsoResolver::class)->lookup($host);
        if ($addresses === []) {
            throw new SsoException('That address doesn’t lead anywhere we can reach.');
        }
        foreach ($addresses as $ip) {
            if (! self::isPublic($ip)) {
                throw new SsoException('That address doesn’t lead anywhere we can reach.', "{$host} resolves to {$ip}, which isn’t a public address.");
            }
        }
        usort($addresses, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return ['host' => trim($host, '[]'), 'port' => (int) ($parts['port'] ?? 443), 'ip' => $addresses[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        $blocked = [
            '0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24',
            '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
            '::/128', '::1/128', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23',
            '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
        ];
        foreach ($blocked as $cidr) {
            if (self::inRange($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    public static function client(string $url): PendingRequest
    {
        $target = self::target($url);
        $request = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->withUserAgent('ServerOS SSO')
            ->withOptions([
                ...HostResolver::NO_PROXY,
                'progress' => function (int|float $expected, int|float $received): void {
                    if ($expected > self::MAX_BYTES || $received > self::MAX_BYTES) {
                        throw new SsoException('The identity provider sent back more than ServerOS reads.', 'More than '.self::MAX_BYTES.' bytes.');
                    }
                },
            ])
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                $size = $response->getBody()->getSize();
                if ($size !== null && $size > self::MAX_BYTES) {
                    throw new SsoException('The identity provider sent back more than ServerOS reads.', 'More than '.self::MAX_BYTES.' bytes.');
                }

                return $response;
            });

        if ($target === null) {
            return $request;
        }
        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];

        return $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]]]);
    }

    /** @param  callable(PendingRequest): PendingRequest|null  $prepare */
    public static function get(string $url, ?callable $prepare = null): Response
    {
        for ($hop = 0; ; $hop++) {
            $request = self::client($url);
            $response = ($prepare !== null ? $prepare($request) : $request)->get($url);
            if (! $response->redirect()) {
                return $response;
            }
            $location = $response->header('Location');
            if ($hop >= self::MAX_REDIRECTS || $location === '') {
                throw new ConnectionException('Too many redirects, or one without a Location.');
            }
            $url = self::resolveLocation($url, $location);
        }
    }

    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $path = (string) ($parts['path'] ?? '/');

        return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = inet_pton($network);
        if ($net === false || strlen($net) !== strlen($packed)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
