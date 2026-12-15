<?php

use App\Mcp\Scopes;
use App\Models\Workspace;
use App\Support\Mcp\McpAnalytics;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.databuddy.api_key' => 'dbdy_test_key', 'services.databuddy.website_id' => null]);
    Http::fake([McpAnalytics::ENDPOINT => Http::response(['success' => true])]);
});

/** @return list<Request> */
function databuddyRequests(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->url() === McpAnalytics::ENDPOINT)
        ->values()
        ->all();
}

/** @return list<array<string, mixed>> */
function databuddyCalls(): array
{
    return collect(databuddyRequests())->flatMap(fn (Request $request) => $request->data())->values()->all();
}

test('each tool call goes to Databuddy with its tool, time and output size, never its arguments or result', function () {
    $workspace = Workspace::factory()->create(['name' => 'Northwind Ops']);
    $key = mcpKey($workspace);

    $response = mcpRequest($workspace, $key, 'tools/call', [
        'name' => 'get_workspace',
        'arguments' => ['probe' => 'argument-that-stays-home'],
        '_meta' => ['io.modelcontextprotocol/clientInfo' => ['name' => 'claude-code', 'version' => '2.1.0']],
    ])->assertOk()->assertJsonPath('result.isError', false);

    $calls = databuddyCalls();
    expect($calls)->toHaveCount(1)
        ->and($calls[0])->toMatchArray([
            'tool' => 'get_workspace',
            'serverName' => 'serveros',
            'serverVersion' => '1.0.0',
            'clientName' => 'claude-code',
            'clientVersion' => '2.1.0',
            'outputChars' => mb_strlen($response->json('result.content.0.text')),
            'environment' => 'testing',
        ])
        ->and($calls[0])->not->toHaveKeys(['error', 'errorCode', 'websiteId'])
        ->and($calls[0]['durationMs'])->toBeInt()
        ->and($calls[0]['timestamp'])->toBeInt();

    $request = databuddyRequests()[0];
    expect($request->hasHeader('Authorization', 'Bearer dbdy_test_key'))->toBeTrue()
        ->and($request->body())->not->toContain('argument-that-stays-home')->not->toContain('Northwind Ops');
});

test('a failed call says why, with a code to group it by', function () {
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace, scopes: [Scopes::READ]);

    expect(mcpCall($workspace, $key, 'dismiss_issues')['error'])->toBeTrue();
    mcpRequest($workspace, $key, 'tools/call', ['name' => 'no_such_tool'])->assertJsonPath('error.code', -32602);

    [$denied, $unknown] = databuddyCalls();
    expect($denied)->toMatchArray(['tool' => 'dismiss_issues', 'errorCode' => 'forbidden'])
        ->and($denied['error'])->toBeString()->not->toStartWith('{')
        ->and($denied)->not->toHaveKey('clientName')
        ->and($unknown)->toMatchArray(['tool' => 'no_such_tool', 'errorCode' => '-32602', 'error' => 'Unknown tool: no_such_tool', 'outputChars' => 0]);
});

test('the calls in one request go to Databuddy together', function () {
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace);
    $call = fn (int $id) => ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'get_workspace', 'arguments' => (object) []]];

    $this->withHeaders(['Authorization' => "Bearer {$key}"])->postJson($workspace->url().'/mcp', [$call(1), $call(2)])->assertOk();

    expect(databuddyRequests())->toHaveCount(1)
        ->and(databuddyCalls())->toHaveCount(2);
});

test('the install server counts as a server of its own', function () {
    $this->postJson('https://serveros.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'check_dns', 'arguments' => (object) []]])
        ->assertOk()->assertJsonPath('result.isError', true);

    expect(databuddyCalls()[0])->toMatchArray([
        'tool' => 'check_dns',
        'serverName' => 'serveros-install',
        'errorCode' => 'tool_error',
        'error' => 'Give the panel’s domain, like panel.example.com.',
    ]);
});

test('nothing is sent without an API key', function () {
    config(['services.databuddy.api_key' => null]);
    $workspace = Workspace::factory()->create();

    mcpCall($workspace, mcpKey($workspace), 'get_workspace');

    expect(databuddyRequests())->toBe([]);
});
