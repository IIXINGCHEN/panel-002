<?php

use App\Enums\Plan;
use App\Models\Integration;
use App\Models\Workspace;
use App\Models\WorkspaceAiKey;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Integrations\Grafana\GrafanaPush;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * A form that's turned down sends the browser back with its input and the
 * errors in the session. Neither may hold the credential that was typed.
 */
function expectSessionWithout(string ...$secrets): void
{
    // serialize() reaches into the error bag too, which json_encode() skips.
    $session = serialize(session()->all());
    foreach ($secrets as $secret) {
        expect($session)->not->toContain($secret);
    }
}

function grafanaAccount(Workspace $workspace): Integration
{
    $credentials = ['url' => 'https://acme.grafana.net', 'token' => 'fake-grafana-service-account-token'];

    return $workspace->integrations()->create([
        'provider' => 'grafana',
        'label' => 'Acme',
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf('grafana', $credentials),
        'status' => Integration::CONNECTED,
    ]);
}

beforeEach(function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['52.95.150.10'];
        }
    });
});

test('a turned-down Grafana metrics form shows the panel’s words, not what the OTLP endpoint said', function () {
    $workspace = Workspace::factory()->create();
    $grafana = grafanaAccount($workspace);
    $token = 'glc_fake-otlp-token-for-tests-1111';
    $form = ['endpoint' => 'https://otlp.example.com/otlp', 'instance' => '1234567', 'token' => $token];
    Http::fake(['otlp.example.com/*' => Http::response(['message' => "bad request for {$token}"], 400)]);

    $this->actingAs($workspace->owner)->put($workspace->url()."/integrations/{$grafana->id}/grafana/push", $form)
        ->assertSessionHasErrors(['endpoint' => 'Grafana turned the request down (HTTP 400).']);
    expectSessionWithout($token);

    Http::swap(new Factory);
    Http::fake(['otlp.example.com/*' => Http::response(['partialSuccess' => ['rejectedDataPoints' => 3, 'errorMessage' => "not for {$token}"]])]);
    $this->actingAs($workspace->owner)->put($workspace->url()."/integrations/{$grafana->id}/grafana/push", $form)
        ->assertSessionHasErrors(['endpoint' => 'Grafana turned the request down (HTTP 200).']);
    expectSessionWithout($token);
});

test('a scheduled push keeps what the endpoint said, without the token as sent, URL-encoded or in the Basic auth value', function () {
    $workspace = Workspace::factory()->create();
    $grafana = grafanaAccount($workspace);
    $token = 'glc_fake+otlp/token-for-tests=3333';
    Http::fake(['otlp.example.com/*' => Http::response([])]);
    $this->actingAs($workspace->owner)->put($workspace->url()."/integrations/{$grafana->id}/grafana/push", [
        'endpoint' => 'https://otlp.example.com/otlp', 'instance' => '1234567', 'token' => $token,
    ])->assertSessionHasNoErrors();

    $basic = base64_encode('1234567:'.$token);
    Http::swap(new Factory);
    Http::fake(['otlp.example.com/*' => Http::response("denied {$token} ".rawurlencode($token)." Basic {$basic}", 400)]);
    app(GrafanaPush::class)->push($grafana->fresh());

    expect($error = GrafanaPush::of($grafana->fresh())['error'])->toBe('The OTLP endpoint answered 400: denied … … Basic ….')
        ->and($error)->not->toContain('token-for-tests');
});

test('a turned-down monitor alerts form keeps the Telegram token and the webhook link out of the session', function () {
    $workspace = Workspace::factory()->create();
    $token = '123456789:fake-telegram-token-for-tests-0000000';
    $webhook = 'https://hooks.example.com/services/fake-webhook-key-for-tests';

    $this->actingAs($workspace->owner)->put($workspace->url().'/monitor-alerts', [
        'email' => 'not a yes or no', 'webhook' => $webhook, 'telegram_chat' => '-1001234567', 'telegram_token' => $token,
    ])->assertSessionHasErrors('email')->assertSessionHasInput('telegram_chat', '-1001234567');

    expect(session()->getOldInput())->not->toHaveKeys(['telegram_token', 'webhook']);
    expectSessionWithout($token, 'fake-webhook-key-for-tests');
});

test('connecting shows one of the panel’s fixed messages, never what the provider says back with the credential in it', function (string $provider, string $field, string $host, array $answer, int $status, string $message) {
    $workspace = Workspace::factory()->create();
    $secret = 'fake-credential-for-tests-'.$provider.'-4444';
    Http::fake([$host.'/*' => Http::response(json_decode(str_replace(['SECRET', 'BASIC'], [$secret, base64_encode('id:'.$secret)], (string) json_encode($answer)), true), $status)]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = [$e->message, $e->context];
    });

    $this->actingAs($workspace->owner)->post($workspace->url().'/integrations/connect/'.$provider, ['credentials' => [$field => $secret]])
        ->assertSessionHasErrors(['credentials.'.$field => $message]);

    expect(Integration::query()->count())->toBe(0);
    expectSessionWithout($secret);
    expect(collect($logged)->firstWhere(0, 'Connecting an integration failed')[1] ?? null)->toHaveKeys(['provider', 'reason', 'status'])->toHaveCount(3)
        ->and(serialize($logged))->not->toContain($secret)->not->toContain(base64_encode('id:'.$secret));
})->with([
    'Cloudflare, in a 200 that says it failed' => ['cloudflare', 'token', 'api.cloudflare.com', ['success' => false, 'errors' => [['code' => 7003, 'message' => 'no token SECRET']]], 200, 'Cloudflare couldn’t use these details. Check them and try again.'],
    'R2, in a 200 that says it failed' => ['r2', 'token', 'api.cloudflare.com', ['success' => false, 'errors' => [['code' => 7003, 'message' => 'no token SECRET']]], 200, 'Cloudflare R2 couldn’t use these details. Check them and try again.'],
    'Linear, in GraphQL errors' => ['linear', 'api_key', 'api.linear.app', ['errors' => [['message' => 'key SECRET is not valid here']]], 200, 'Linear turned the request down (HTTP 200).'],
    'Linear, refusing a permission' => ['linear', 'api_key', 'api.linear.app', ['errors' => [['message' => 'SECRET may not', 'extensions' => ['code' => 'FORBIDDEN']]]], 200, 'Linear says these details aren’t allowed to do that. Check their permissions.'],
    'DigitalOcean, in a plain HTTP error' => ['digitalocean', 'token', 'api.digitalocean.com', ['id' => 'bad_request', 'message' => 'token SECRET (Basic BASIC) is malformed'], 400, 'DigitalOcean turned the request down (HTTP 400).'],
]);

test('a turned-down AI key form keeps the key out of the session', function () {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key']], 401)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $key = 'sk-proj-fake-'.str_repeat('c', 40);

    $this->actingAs($workspace->owner)->put($workspace->url().'/settings/ai/openai', ['key' => $key, 'model' => 'gpt-test'])
        ->assertSessionHasErrors(['key' => 'OpenAI didn’t accept that key.'])
        ->assertSessionHasInput('model', 'gpt-test');

    expect(WorkspaceAiKey::query()->count())->toBe(0)
        ->and(session()->getOldInput())->not->toHaveKey('key');
    expectSessionWithout($key);
});

test('a turned-down GitHub App form keeps the client secret, private key and webhook secret out of the session', function () {
    config()->set('services.github_app', ['id' => null, 'slug' => null, 'client_id' => null, 'client_secret' => null, 'private_key' => null, 'webhook_secret' => null]);
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app' => Http::response(['id' => 4242, 'slug' => 'serveros-acme']),
        'github.com/login/oauth/access_token' => Http::response(['error' => 'incorrect_client_credentials']),
    ]);
    $workspace = Workspace::factory()->create();
    $form = ['app_id' => '4242', 'client_id' => 'Iv23liabc', 'client_secret' => 'fake-client-secret-for-tests', 'private_key' => $pem, 'webhook_secret' => 'fake-webhook-secret-for-tests'];

    $this->actingAs($workspace->owner)->put($workspace->url().'/settings/github/app', $form)
        ->assertSessionHasErrors('client_secret')
        ->assertSessionHasInput('client_id', 'Iv23liabc');

    expect(session()->getOldInput())->not->toHaveKeys(['client_secret', 'private_key', 'webhook_secret']);
    expectSessionWithout('fake-client-secret-for-tests', 'fake-webhook-secret-for-tests', explode("\n", $pem)[1]);
});
