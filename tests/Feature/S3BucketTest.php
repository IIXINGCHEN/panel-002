<?php

use App\Support\Backups\BackupDestinations;
use App\Support\Backups\S3Bucket;
use App\Support\Backups\S3Probe;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeS3Bucket;

beforeEach(function () {
    config(['serveros.edition' => 'self-hosted']);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return str_contains($host, 'nowhere') ? [] : ['52.95.150.10'];
        }
    });
});

/** @return array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string} */
function bucketSettings(bool $pathStyle = false, string $endpoint = 'storage.example.com'): array
{
    return ['endpoint' => $endpoint, 'region' => 'auto', 'bucket' => 'panel-test', 'access_key' => 'test-access', 'secret_key' => 'test-secret', 'path_style' => $pathStyle, 'prefix' => 'team'];
}

/** The signature for the request as it was really sent: its Host header, path and query. */
function signedAsSent(Request $request): string
{
    $sent = $request->toPsrRequest();
    parse_str($sent->getUri()->getQuery(), $query);

    return S3Bucket::sign(['region' => 'auto', 'access_key' => 'test-access', 'secret_key' => 'test-secret'], $sent->getMethod(), $sent->getHeaderLine('Host'), $sent->getUri()->getPath(), $query, $sent->getHeaderLine('x-amz-content-sha256'), $sent->getHeaderLine('x-amz-date'))['Authorization'];
}

test('listing and other S3 requests are signed the AWS way', function () {
    // The "GET Bucket (List Objects)" example in AWS's Signature Version 4 docs.
    $headers = S3Bucket::sign(
        ['region' => 'us-east-1', 'access_key' => 'AKIAIOSFODNN7EXAMPLE', 'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'GET',
        'examplebucket.s3.amazonaws.com',
        '/',
        ['prefix' => 'J', 'max-keys' => '2'],
        'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
        '20130524T000000Z',
    );

    expect($headers['Authorization'])->toEndWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7')
        // The destination check signs its PUT the same way as before.
        ->and(app(S3Probe::class)->sign(['region' => 'us-east-1', 'access_key' => 'a', 'secret_key' => 's'], 'h', '/k', 'body', '20130524T000000Z'))
        ->toBe(S3Bucket::sign(['region' => 'us-east-1', 'access_key' => 'a', 'secret_key' => 's'], 'PUT', 'h', '/k', [], hash('sha256', 'body'), '20130524T000000Z'));
});

test('objects go in, in parts, are listed and removed, under the destination’s prefix', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(), app(HostResolver::class));

    $bucket->put($bucket->key('a/one.bin'), 'one');
    $id = $bucket->startUpload($bucket->key('a/two.bin'));
    $etags = [1 => $bucket->uploadPart($bucket->key('a/two.bin'), $id, 1, 'tw'), 2 => $bucket->uploadPart($bucket->key('a/two.bin'), $id, 2, 'o')];
    $bucket->finishUpload($bucket->key('a/two.bin'), $id, $etags);

    expect($fake->objects)->toBe(['team/a/one.bin' => 'one', 'team/a/two.bin' => 'two'])
        ->and($bucket->keys('team/a/'))->toBe(['team/a/one.bin', 'team/a/two.bin'])
        ->and($fake->requests)->toContain('PUT /team/a/one.bin', 'POST /team/a/two.bin?uploads=', 'PUT /team/a/two.bin?partNumber=1&uploadId=upload-0', 'GET /?list-type=2&prefix=team%2Fa%2F');
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://panel-test.storage.example.com/')
        && str_contains($r->header('Authorization')[0] ?? '', 'Credential=test-access/'));

    $bucket->delete('team/a/one.bin');
    expect(array_keys($fake->objects))->toBe(['team/a/two.bin']);
});

test('a path-style bucket has its name in the path', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(pathStyle: true), app(HostResolver::class));

    $bucket->put('team/x', 'x');
    $bucket->keys('team/');

    expect($fake->requests)->toBe(['PUT /panel-test/team/x', 'GET /panel-test?list-type=2&prefix=team%2F']);
});

test('the storage’s errors come back in words, a 200 with an error included', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(), app(HostResolver::class));

    $fake->fail = fn (Request $r, array $q) => isset($q['uploadId']) && $r->method() === 'POST'
        ? Http::response('<Error><Code>InternalError</Code></Error>', 200)
        : ($r->method() === 'PUT' ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403) : null);

    expect(fn () => $bucket->put('team/x', 'x'))->toThrow(RuntimeException::class, 'The keys can\'t write to panel-test.')
        ->and(fn () => $bucket->finishUpload('team/x', 'upload-9', [1 => '"e"']))->toThrow(RuntimeException::class, 'The storage answered HTTP 200.');

    // An abort that fails doesn't hide what went wrong first.
    $fake->fail = fn () => Http::response('', 500);
    $bucket->abortUpload('team/x', 'upload-9');
    expect(end($fake->requests))->toBe('DELETE /team/x?uploadId=upload-9');
});

test('an endpoint that can’t be looked up is refused before anything is sent', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(endpoint: 'nowhere.example.com'), app(HostResolver::class));

    expect(fn () => $bucket->put('team/x', 'x'))->toThrow(RuntimeException::class, "Couldn't reach nowhere.example.com, or it points into a private network.")
        ->and($fake->requests)->toBe([]);
});

test('an endpoint with its own port signs the Host that is sent, and is reached on that port', function (bool $pathStyle, string $host) {
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent[] = [$request, $options];

        return Http::response('<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>');
    });
    $bucket = new S3Bucket(bucketSettings($pathStyle, 'storage.example.com:9000'), app(HostResolver::class));

    $bucket->put('team/x', 'x');
    $bucket->keys('team/');

    expect($sent)->toHaveCount(2);
    foreach ($sent as [$request, $options]) {
        expect($request->toPsrRequest()->getHeaderLine('Host'))->toBe("{$host}:9000")
            ->and($request->header('Authorization')[0])->toBe(signedAsSent($request))
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(["{$host}:9000:52.95.150.10"]);
    }
})->with([
    'virtual-hosted' => [false, 'panel-test.storage.example.com'],
    'path-style' => [true, 'storage.example.com'],
]);

test('an endpoint typed with :443 is saved without it, so its requests sign the Host that is sent', function () {
    Http::fake(['*' => Http::response('')]);
    $data = app(BackupDestinations::class)->s3([
        'name' => 'Panel', 'endpoint' => 'https://storage.example.com:443/', 'region' => 'auto', 'bucket' => 'panel-test',
        'access_key' => 'test-access', 'secret_key' => 'test-secret',
    ]);
    $sent = collect(Http::recorded())->pluck(0)->all();

    expect($data['settings']['endpoint'])->toBe('storage.example.com')
        ->and($sent)->toHaveCount(1)->and($sent[0]->toPsrRequest()->getHeaderLine('Host'))->toBe('panel-test.storage.example.com')
        ->and($sent[0]->header('Authorization')[0])->toBe(signedAsSent($sent[0]));
});

test('an object’s size is read from the list, for its exact key only', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(), app(HostResolver::class));
    $fake->objects = ['team/a.tar.enc.old' => 'a longer one', 'team/a&b.tar.enc' => 'four', 'team/c.tar.enc' => ''];

    expect($bucket->size('team/a.tar.enc'))->toBeNull()
        ->and($bucket->size('team/a&b.tar.enc'))->toBe(4)
        ->and($bucket->size('team/c.tar.enc'))->toBe(0)
        ->and($fake->requests[0])->toBe('GET /?list-type=2&prefix=team%2Fa.tar.enc');
});

test('listing follows continuation tokens, and stops if the storage sends one it sent before', function () {
    $fake = FakeS3Bucket::fake();
    $bucket = new S3Bucket(bucketSettings(), app(HostResolver::class));
    $page = fn (string $keys, ?string $next) => Http::response('<ListBucketResult><IsTruncated>'.($next === null ? 'false' : 'true').'</IsTruncated>'.$keys
        .($next === null ? '' : '<NextContinuationToken>'.$next.'</NextContinuationToken>').'</ListBucketResult>');
    $fake->fail = fn (Request $r, array $q) => $r->method() !== 'GET' ? null : match ($q['continuation-token'] ?? null) {
        null => $page('<Contents><Key>team/a&amp;1</Key></Contents>', 't+/=&amp;2'),
        't+/=&2' => $page('<Contents><Key>team/b</Key></Contents>', null),
    };

    expect($bucket->keys('team/'))->toBe(['team/a&1', 'team/b'])
        ->and($fake->requests)->toBe(['GET /?list-type=2&prefix=team%2F', 'GET /?continuation-token=t%2B%2F%3D%262&list-type=2&prefix=team%2F']);

    // A, B, A: pages that go round in a circle, not only the same token twice in a row.
    $fake->requests = [];
    $fake->fail = fn (Request $r, array $q) => $r->method() !== 'GET' ? null : match ($q['continuation-token'] ?? null) {
        null, 'B' => $page('<Contents><Key>team/x</Key></Contents>', 'A'),
        'A' => $page('<Contents><Key>team/y</Key></Contents>', 'B'),
    };
    expect(fn () => $bucket->keys('team/'))->toThrow(RuntimeException::class, 'storage.example.com sent a page of the list it had already sent.')
        ->and($fake->requests)->toHaveCount(3);
});
