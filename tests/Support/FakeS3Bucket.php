<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An S3-compatible bucket in memory, so tests never call a real one: put,
 * multipart uploads, ListObjectsV2 and delete. It records every request as
 * "METHOD /path?query", and $fail can answer some requests itself.
 */
final class FakeS3Bucket
{
    /** @var array<string, string> by key */
    public array $objects = [];

    /** @var array<string, array<int, string>> parts by upload id */
    public array $uploads = [];

    /** @var list<string> */
    public array $requests = [];

    private int $uploadIds = 0;

    /** @var (callable(Request, array<string, string>): mixed)|null */
    public $fail = null;

    public static function fake(): self
    {
        $bucket = new self;
        Http::fake(fn (Request $request) => $bucket->answer($request));

        return $bucket;
    }

    private function answer(Request $request): mixed
    {
        $url = parse_url($request->url());
        parse_str($url['query'] ?? '', $query);
        /** @var array<string, string> $query */
        $key = ltrim(rawurldecode($url['path'] ?? '/'), '/');
        $this->requests[] = $request->method().' '.($url['path'] ?? '/').(isset($url['query']) ? '?'.$url['query'] : '');
        if ($this->fail !== null && ($response = ($this->fail)($request, $query)) !== null) {
            return $response;
        }

        if ($request->method() === 'POST' && array_key_exists('uploads', $query)) {
            $id = 'upload-'.$this->uploadIds++;
            $this->uploads[$id] = [];

            return Http::response("<InitiateMultipartUploadResult><UploadId>{$id}</UploadId></InitiateMultipartUploadResult>");
        }
        if (isset($query['uploadId']) && ! isset($this->uploads[$query['uploadId']])) {
            // Finished or called off: S3 no longer knows the upload.
            return Http::response('<Error><Code>NoSuchUpload</Code></Error>', 404);
        }
        if ($request->method() === 'PUT' && isset($query['partNumber'])) {
            $this->uploads[$query['uploadId']][(int) $query['partNumber']] = $request->body();

            return Http::response('', 200, ['ETag' => '"etag-'.$query['partNumber'].'"']);
        }
        if ($request->method() === 'POST' && isset($query['uploadId'])) {
            $parts = $this->uploads[$query['uploadId']];
            ksort($parts);
            $this->objects[$key] = implode('', $parts);
            unset($this->uploads[$query['uploadId']]);

            return Http::response('<CompleteMultipartUploadResult></CompleteMultipartUploadResult>');
        }
        if ($request->method() === 'PUT') {
            $this->objects[$key] = $request->body();

            return Http::response('');
        }
        if ($request->method() === 'GET') {
            $keys = array_filter(array_keys($this->objects), fn (string $k) => str_starts_with($k, $query['prefix'] ?? ''));

            return Http::response('<ListBucketResult><IsTruncated>false</IsTruncated>'
                .implode('', array_map(fn (string $k) => '<Contents><Key>'.htmlspecialchars($k, ENT_XML1).'</Key><Size>'.strlen($this->objects[$k]).'</Size></Contents>', $keys))
                .'</ListBucketResult>');
        }
        if ($request->method() === 'DELETE' && isset($query['uploadId'])) {
            unset($this->uploads[$query['uploadId']]);

            return Http::response('', 204);
        }
        unset($this->objects[$key]);

        return Http::response('', 204);
    }
}
