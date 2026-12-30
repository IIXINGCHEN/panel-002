<?php

namespace App\Support\Backups;

use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class S3Probe
{
    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @param  array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string}  $s
     */
    public function check(array $s): ?string
    {
        $key = trim($s['prefix'].'/.serveros-check', '/');
        $body = 'ServerOS can write here.';
        $host = $s['path_style'] ? $s['endpoint'] : "{$s['bucket']}.{$s['endpoint']}";
        $path = '/'.($s['path_style'] ? $s['bucket'].'/' : '').implode('/', array_map('rawurlencode', explode('/', $key)));
        $headers = $this->sign($s, $host, $path, $body, gmdate('Ymd\THis\Z'));

        $name = (string) parse_url("https://{$host}", PHP_URL_HOST);
        $port = parse_url("https://{$host}", PHP_URL_PORT) ?? 443;
        $addresses = $name === '' ? [] : $this->resolver->resolveOnLan($name);
        if ($addresses === []) {
            return "Couldn't reach {$s['endpoint']}, or it points into a private network.";
        }
        $ip = str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];

        try {
            $response = Http::withHeaders($headers)
                ->withBody($body, 'text/plain')
                ->timeout(15)
                ->withOptions(['allow_redirects' => false, ...HostResolver::NO_PROXY, 'curl' => [CURLOPT_RESOLVE => ["{$name}:{$port}:{$ip}"]]])
                ->put("https://{$host}{$path}");
        } catch (ConnectionException) {
            return "Couldn't reach {$s['endpoint']}. Check the endpoint.";
        }

        if ($response->successful()) {
            return null;
        }

        return S3Bucket::explain($response, $s['bucket']);
    }

    /**
     * @param  array{region: string, access_key: string, secret_key: string}  $s
     * @return array<string, string>
     */
    public function sign(array $s, string $host, string $path, string $body, string $timestamp): array
    {
        return S3Bucket::sign($s, 'PUT', $host, $path, [], hash('sha256', $body), $timestamp);
    }
}
