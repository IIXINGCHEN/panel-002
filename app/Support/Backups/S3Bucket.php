<?php

namespace App\Support\Backups;

use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Signed requests (SigV4) to an S3-compatible bucket, from the panel itself:
 * putting, uploading in parts, listing and deleting objects. Like S3Probe,
 * it looks the endpoint up once per instance and sends every request to that
 * address, never one in a private network unless the install allows that.
 *
 * @phpstan-type Settings array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string}
 */
final class S3Bucket
{
    private const string EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private ?string $address = null;

    /** @param Settings $s */
    public function __construct(private readonly array $s, private readonly HostResolver $resolver) {}

    /** The object's full key: the destination's prefix, then $path. */
    public function key(string $path): string
    {
        return trim($this->s['prefix'].'/'.$path, '/');
    }

    public function put(string $key, string $body): void
    {
        $this->send('PUT', $key, [], $body);
    }

    public function startUpload(string $key): string
    {
        $response = $this->send('POST', $key, ['uploads' => '']);
        if (preg_match('/<UploadId>([^<]{1,1024})<\/UploadId>/', $response->body(), $m) !== 1) {
            throw new RuntimeException("{$this->s['endpoint']} didn’t start the upload.");
        }

        return html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES);
    }

    /** @return string the part's ETag, for finishUpload */
    public function uploadPart(string $key, string $uploadId, int $number, string $body): string
    {
        $etag = $this->send('PUT', $key, ['partNumber' => (string) $number, 'uploadId' => $uploadId], $body)->header('ETag');
        if ($etag === '') {
            throw new RuntimeException("{$this->s['endpoint']} didn’t confirm part {$number} of the upload.");
        }

        return $etag;
    }

    /** @param array<int, string> $etags by part number */
    public function finishUpload(string $key, string $uploadId, array $etags): void
    {
        $parts = '';
        foreach ($etags as $number => $etag) {
            $parts .= '<Part><PartNumber>'.$number.'</PartNumber><ETag>'.htmlspecialchars($etag, ENT_XML1).'</ETag></Part>';
        }
        // S3 can answer 200 and still fail, with an error in the body.
        $response = $this->send('POST', $key, ['uploadId' => $uploadId], '<CompleteMultipartUpload>'.$parts.'</CompleteMultipartUpload>');
        if (str_contains($response->body(), '<Error>')) {
            throw new RuntimeException(self::explain($response, $this->s['bucket']));
        }
    }

    public function abortUpload(string $key, string $uploadId): void
    {
        try {
            $this->send('DELETE', $key, ['uploadId' => $uploadId]);
        } catch (Throwable $e) {
            // An abort that fails leaves parts the bucket bills for until a
            // lifecycle rule (AbortIncompleteMultipartUpload) clears them.
            report($e);
        }
    }

    /** @return list<string> every key under $prefix */
    public function keys(string $prefix): array
    {
        $keys = [];
        $token = null;
        $seen = [];
        do {
            $query = ['list-type' => '2', 'prefix' => $prefix] + ($token === null ? [] : ['continuation-token' => $token]);
            $body = $this->send('GET', '', $query)->body();
            preg_match_all('/<Key>([^<]*)<\/Key>/', $body, $m);
            foreach ($m[1] as $key) {
                $keys[] = html_entity_decode($key, ENT_XML1 | ENT_QUOTES);
            }
            $token = str_contains($body, '<IsTruncated>true</IsTruncated>') && preg_match('/<NextContinuationToken>([^<]+)<\/NextContinuationToken>/', $body, $t) === 1
                ? html_entity_decode($t[1], ENT_XML1 | ENT_QUOTES)
                : null;
            if ($token !== null) {
                // A token seen before means the pages go round in a circle.
                if (isset($seen[$token])) {
                    throw new RuntimeException("{$this->s['endpoint']} sent a page of the list it had already sent.");
                }
                $seen[$token] = true;
            }
        } while ($token !== null);

        return $keys;
    }

    /** The size of the object at $key exactly, or null when there's none. */
    public function size(string $key): ?int
    {
        // Listed by $key as the prefix: $key sorts first, before any longer key that starts with it.
        $body = $this->send('GET', '', ['list-type' => '2', 'prefix' => $key])->body();
        preg_match_all('/<Contents>(.*?)<\/Contents>/s', $body, $m);
        foreach ($m[1] as $object) {
            if (preg_match('/<Key>([^<]*)<\/Key>/', $object, $k) === 1 && html_entity_decode($k[1], ENT_XML1 | ENT_QUOTES) === $key) {
                return preg_match('/<Size>(\d{1,19})<\/Size>/', $object, $size) === 1 ? (int) $size[1] : null;
            }
        }

        return null;
    }

    public function delete(string $key): void
    {
        $this->send('DELETE', $key, []);
    }

    /**
     * The SigV4 headers for a request. Signs host, x-amz-content-sha256 and x-amz-date.
     *
     * @param  array{region: string, access_key: string, secret_key: string}  $s
     * @param  array<string, string>  $query
     * @return array<string, string>
     */
    public static function sign(array $s, string $method, string $host, string $path, array $query, string $hash, string $timestamp): array
    {
        $date = substr($timestamp, 0, 8);
        $canonical = "{$method}\n{$path}\n".self::query($query)."\nhost:{$host}\nx-amz-content-sha256:{$hash}\nx-amz-date:{$timestamp}\n\nhost;x-amz-content-sha256;x-amz-date\n{$hash}";
        $scope = "{$date}/{$s['region']}/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n{$timestamp}\n{$scope}\n".hash('sha256', $canonical);

        $key = hash_hmac('sha256', $date, 'AWS4'.$s['secret_key'], true);
        $key = hash_hmac('sha256', $s['region'], $key, true);
        $key = hash_hmac('sha256', 's3', $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);

        return [
            'x-amz-date' => $timestamp,
            'x-amz-content-sha256' => $hash,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$s['access_key']}/{$scope}, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=".hash_hmac('sha256', $toSign, $key),
        ];
    }

    /** What went wrong, in words, from a failed answer. */
    public static function explain(Response $response, string $bucket): string
    {
        $code = preg_match('/<Code>([A-Za-z]{1,64})<\/Code>/', $response->body(), $m) === 1 ? $m[1] : null;

        return match ($code) {
            'NoSuchBucket' => "There's no bucket called {$bucket} there.",
            'InvalidAccessKeyId', 'SignatureDoesNotMatch' => 'Those keys were turned down. Check the access key and secret.',
            'AccessDenied' => "The keys can't write to {$bucket}.",
            'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException' => 'The region looks wrong for this bucket.',
            // Only codes it knows: the storage's own words can repeat the access key it was sent.
            default => "The storage answered HTTP {$response->status()}.",
        };
    }

    /** @param array<string, string> $query */
    private static function query(array $query): string
    {
        ksort($query, SORT_STRING);
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode($name).'='.rawurlencode($value);
        }

        return implode('&', $pairs);
    }

    /** @param array<string, string> $query */
    private function send(string $method, string $key, array $query, string $body = ''): Response
    {
        $s = $this->s;
        $host = $s['path_style'] ? $s['endpoint'] : "{$s['bucket']}.{$s['endpoint']}";
        $path = '/'.($s['path_style'] ? $s['bucket'].'/' : '').implode('/', array_map('rawurlencode', explode('/', $key)));
        if ($key === '' && $s['path_style']) {
            $path = '/'.$s['bucket'];
        }
        $name = (string) parse_url("https://{$host}", PHP_URL_HOST);
        $port = parse_url("https://{$host}", PHP_URL_PORT) ?? 443;
        $this->address ??= $this->resolve($name);

        $headers = self::sign($s, $method, $host, $path, $query, $body === '' ? self::EMPTY_HASH : hash('sha256', $body), gmdate('Ymd\THis\Z'));
        $url = "https://{$host}{$path}".($query === [] ? '' : '?'.self::query($query));

        try {
            $request = Http::withHeaders($headers)->timeout(300);
            if ($method === 'PUT' || $method === 'POST') {
                $request = $request->withBody($body, 'application/octet-stream');
            }
            $response = $request
                ->withOptions(['allow_redirects' => false, ...HostResolver::NO_PROXY, 'curl' => [CURLOPT_RESOLVE => ["{$name}:{$port}:{$this->address}"]]])
                ->send($method, $url);
        } catch (ConnectionException) {
            throw new RuntimeException("Couldn't reach {$s['endpoint']}.");
        } catch (RequestException $e) {
            throw new RuntimeException(self::explain($e->response, $s['bucket']));
        }

        if (! $response->successful()) {
            throw new RuntimeException(self::explain($response, $this->s['bucket']));
        }

        return $response;
    }

    private function resolve(string $name): string
    {
        $addresses = $name === '' ? [] : $this->resolver->resolveOnLan($name);
        if ($addresses === []) {
            throw new RuntimeException("Couldn't reach {$this->s['endpoint']}, or it points into a private network.");
        }

        return str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];
    }
}
