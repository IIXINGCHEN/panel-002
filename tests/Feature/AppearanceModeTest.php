<?php

use App\Mcp\McpContext;
use App\Mcp\Scopes;
use App\Mcp\ToolError;
use App\Mcp\Tools\Theme\GetAppearanceMode;
use App\Mcp\Tools\Theme\SetAppearanceMode;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Theme\DashboardTheme;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function appearanceMember(Workspace $workspace, string $role = 'viewer'): User
{
    $user = User::factory()->create();
    $workspace->members()->attach($user, ['role' => $role]);

    return $user;
}

/** @return list<array<string, mixed>> */
function appearanceEvents(string $body): array
{
    return array_values(array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", $body))));
}

/** @param  list<array{0: string, 1: array<string, mixed>}>  $calls */
function appearanceTurn(string $content = '', array $calls = []): array
{
    return ['model' => 'openai/gpt-oss-120b', 'choices' => [['message' => array_filter([
        'role' => 'assistant',
        'content' => $content,
        'tool_calls' => array_map(fn (array $c, int $i) => ['id' => 'call_'.$c[0].$i, 'type' => 'function', 'function' => ['name' => $c[0], 'arguments' => json_encode((object) $c[1])]], $calls, array_keys($calls)) ?: null,
    ])]]];
}

test('set_appearance_mode saves each mode for the person calling it, and nobody else', function () {
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1, 'theme_css' => 'html:root { --ds-accent: #1621d1; }']);
    $viewer = appearanceMember($workspace);
    $other = appearanceMember($workspace, 'admin');
    $other->forceFill(['appearance' => 'light'])->save();
    $key = mcpKey($workspace, $viewer);

    $first = mcpCall($workspace, $key, 'set_appearance_mode', ['mode' => 'dark']);
    expect($first['error'])->toBeFalse()
        ->and($first['data'])->toMatchArray(['previous' => null, 'mode' => 'dark', 'forced' => null, 'summary' => 'Appearance set to Dark']);

    $previous = 'dark';
    foreach (['light', 'system', 'dark'] as $mode) {
        $result = mcpCall($workspace, $key, 'set_appearance_mode', ['mode' => $mode])['data'];

        expect($result)->toMatchArray(['previous' => $previous, 'mode' => $mode])
            ->and($viewer->fresh()->appearance)->toBe($mode);
        $previous = $mode;
    }
    expect(mcpCall($workspace, $key, 'set_appearance_mode', ['mode' => 'system'])['data']['note'])->toContain('follows their device');

    // Every save counts, so the dashboard can tell a newer mode from a page cached the same second.
    expect($viewer->fresh()->appearance_version)->toBe(5)
        ->and($other->fresh()->appearance_version)->toBe(0);

    expect($other->fresh()->appearance)->toBe('light')
        ->and($workspace->owner->fresh()->appearance)->toBeNull()
        ->and($workspace->fresh()->theme_css)->toBe('html:root { --ds-accent: #1621d1; }');
});

test('set_appearance_mode refuses a mode that isn’t system, light or dark', function () {
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $key = mcpKey($workspace);

    foreach ([['mode' => 'purple'], ['mode' => 'Dark'], []] as $arguments) {
        $result = mcpCall($workspace, $key, 'set_appearance_mode', $arguments);

        expect($result['error'])->toBeTrue()
            ->and($result['text'])->toMatch('/mode must be system, light or dark|Say which mode/');
    }
    expect($workspace->owner->fresh()->appearance)->toBeNull();
});

test('a read-only connection can read the mode but not change it', function () {
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $workspace->owner->forceFill(['appearance' => 'light'])->save();
    $key = mcpKey($workspace, scopes: [Scopes::READ]);
    $tools = collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name');

    expect($tools)->toContain('get_appearance_mode')->not->toContain('set_appearance_mode');

    $refused = mcpCall($workspace, $key, 'set_appearance_mode', ['mode' => 'dark']);
    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain('read-only')
        ->and($workspace->owner->fresh()->appearance)->toBe('light')
        ->and(mcpCall($workspace, $key, 'get_appearance_mode')['data'])->toMatchArray(['mode' => 'light', 'saved' => true, 'forced' => null]);
});

test('get_appearance_mode says when the theme forces a mode, and set_appearance_mode still saves and says so', function () {
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $key = mcpKey($workspace);

    expect(mcpCall($workspace, $key, 'get_appearance_mode')['data'])
        ->toMatchArray(['mode' => 'system', 'saved' => false, 'forced' => null, 'forcedBy' => null]);

    $workspace->forceFill(['theme_css' => "html:root {\n    --theme-appearance: dark;\n}"])->save();
    $read = mcpCall($workspace, $key, 'get_appearance_mode')['data'];
    expect($read)->toMatchArray(['mode' => 'system', 'forced' => 'dark', 'forcedBy' => 'published'])
        ->and($read['note'])->toContain('workspace’s theme is made for dark mode');

    $set = mcpCall($workspace, $key, 'set_appearance_mode', ['mode' => 'light'])['data'];
    expect($set)->toMatchArray(['mode' => 'light', 'forced' => 'dark', 'forcedBy' => 'published', 'summary' => 'Appearance set to Light, but the theme keeps it dark'])
        ->and($set['note'])->toContain('Their choice is saved')
        ->and($workspace->owner->fresh()->appearance)->toBe('light');

    $workspace->forceFill(['theme_draft_css' => 'html:root { --theme-appearance: light; }', 'theme_draft_user_id' => $workspace->owner->id])->save();
    expect(mcpCall($workspace, $key, 'get_appearance_mode')['data'])->toMatchArray(['forced' => 'light', 'forcedBy' => 'draft']);
});

test('with the theme turned off for the session (?theme=off), neither appearance tool says the theme forces a mode', function () {
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1, 'theme_css' => "html:root {\n    --theme-appearance: dark;\n}"]);
    $member = $workspace->owner;
    $context = new McpContext($workspace, $member, via: 'assistant');

    // Ask AI runs in the person's session, which ?theme=off has switched the theme off in.
    $request = HttpRequest::create('/');
    $session = app('session')->driver();
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    expect(app(GetAppearanceMode::class)->handle($context, [])['forced'])->toBe('dark');

    $session->put(DashboardTheme::OFF_SESSION, true);
    $read = app(GetAppearanceMode::class)->handle($context, []);
    expect($read)->toMatchArray(['forced' => null, 'forcedBy' => null, 'summary' => 'System mode'])
        ->and($read['note'])->toContain('haven’t picked a mode')
        ->and($read['note'])->not->toContain('made for dark');

    $set = app(SetAppearanceMode::class)->handle($context, ['mode' => 'light']);
    expect($set)->toMatchArray(['mode' => 'light', 'forced' => null, 'forcedBy' => null, 'summary' => 'Appearance set to Light', 'note' => null])
        ->and($member->fresh()->appearance)->toBe('light');

    // Back on with ?theme=on: the theme forces its mode again.
    $session->put(DashboardTheme::OFF_SESSION, false);
    expect(app(GetAppearanceMode::class)->handle($context, [])['forced'])->toBe('dark');
});

test('the appearance switch saves the same value, and every page starts in the saved mode', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)->put('/settings/appearance/mode', ['mode' => 'purple'])->assertSessionHasErrors('mode');
    $this->actingAs($owner)->put('/settings/appearance/mode', ['mode' => 'dark'])->assertSessionHasNoErrors();
    expect($owner->fresh()->appearance)->toBe('dark');

    // The switch asks for auth only, so changing the mode doesn't reload the rest of the page.
    $settings = $workspace->url().'/settings/appearance';
    $version = (string) $this->actingAs($owner)->get($settings)->viewData('page')['version'];
    $reload = $this->actingAs($owner)->from($settings)->followingRedirects()
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'workspace/settings/Appearance', 'X-Inertia-Partial-Data' => 'auth'])
        ->put('/settings/appearance/mode', ['mode' => 'dark'])->assertOk();
    expect($reload->json('props.auth.user.appearance'))->toBe('dark')
        ->and($reload->json('props.auth.user.appearance_version'))->toBe(2)
        ->and($reload->json('props.workspaceTheme'))->toBeNull()
        ->and($reload->json('props.workspaces'))->toBeNull();
    $this->flushHeaders();

    // This browser last picked light, but the account says dark: the page starts dark, and the
    // browser's own choice is set to dark before the app reads it, so light never shows.
    $this->actingAs($owner)->withUnencryptedCookie('appearance', 'light')->get($workspace->url().'/machines')
        ->assertSee('<html lang="en" class="dark"', false)
        ->assertSee("const appearance = 'dark'", false)
        ->assertSee("localStorage.setItem('appearance', appearance)", false)
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.appearance', 'dark'));

    // With nothing saved on the account, the browser keeps its own choice.
    $someone = User::factory()->create();
    $this->actingAs($someone)->withUnencryptedCookie('appearance', 'dark')->get('/settings/appearance')
        ->assertSee('class="dark"', false)
        ->assertDontSee("localStorage.setItem('appearance', appearance)", false);
    $this->actingAs($someone)->withUnencryptedCookie('appearance', 'nonsense')->get('/settings/appearance')->assertSee("const appearance = 'system'", false);
});

test('Ask AI asks before changing the appearance, and the open page reloads the saved mode', function () {
    config()->set('services.groq.key', 'test-key');
    config()->set('services.groq.model', 'openai/gpt-oss-120b');
    Http::fake(['api.groq.com/*' => Http::sequence()
        ->push(appearanceTurn(calls: [['load_tools', ['names' => ['set_appearance_mode']]]]))
        ->push(appearanceTurn(calls: [['set_appearance_mode', ['mode' => 'system']]]))
        ->push(appearanceTurn('Your dashboard now follows your system.'))]);

    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $owner = $workspace->owner;
    $owner->forceFill(['appearance' => 'dark'])->save();
    $url = $workspace->url().'/assistant';

    $events = appearanceEvents($this->actingAs($owner)->post($url, ['message' => 'Set my theme to system mode'])->streamedContent());
    $approval = collect($events)->firstWhere('type', 'approval');
    expect($approval)->toMatchArray(['tool' => 'set_appearance_mode', 'title' => 'Change appearance to System', 'destructive' => false, 'alwaysAsk' => false])
        ->and($owner->fresh()->appearance)->toBe('dark');

    $chat = collect($events)->firstWhere('type', 'chat')['id'];
    $events = appearanceEvents($this->actingAs($owner)->post("{$url}/decide", ['chat' => $chat, 'call' => $approval['id'], 'approve' => true])->streamedContent());
    $result = collect($events)->firstWhere('type', 'result');
    expect($result)->toMatchArray(['id' => $approval['id'], 'ok' => true, 'summary' => 'Appearance set to System', 'url' => null])
        ->and(collect($events)->where('type', 'navigate'))->toBeEmpty()
        ->and($owner->fresh()->appearance)->toBe('system');

    // On that result the panel reloads only auth, which brings the new mode to the open page.
    $this->actingAs($owner)->get($workspace->url().'/machines')
        ->assertInertia(fn (Assert $page) => $page->reloadOnly('auth', fn (Assert $reload) => $reload->where('auth.user.appearance', 'system')));

    Http::assertSent(fn (Request $request) => str_contains($request['messages'][0]['content'], 'For light, dark or system mode, use set_appearance_mode. For colours and fonts, use update_dashboard_theme.'));
});

test('staff viewing as someone can’t change their saved mode with the switch, and their mode isn’t copied into the staff browser', function () {
    $boss = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create();
    $sam = $workspace->owner;
    $sam->forceFill(['appearance' => 'dark'])->save();
    $version = $sam->fresh()->appearance_version;

    $this->actingAs($boss)->post(viewAsUrl($sam), ['reason' => 'Their dashboard looks wrong']);

    $this->from('/settings/appearance')->put('/settings/appearance/mode', ['mode' => 'light'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasNoErrors();
    expect($sam->fresh()->appearance)->toBe('dark')
        ->and($sam->fresh()->appearance_version)->toBe($version);

    // The staff browser last picked light: the page starts light, and Sam's dark is not written into it.
    $this->withUnencryptedCookie('appearance', 'light')->get($workspace->url().'/machines')
        ->assertSee("const appearance = 'light'", false)
        ->assertDontSee("localStorage.setItem('appearance', appearance)", false)
        ->assertInertia(fn (Assert $page) => $page->where('viewingAs.name', $sam->name));

    // Sam's own pages still start in Sam's saved mode.
    $this->post(rtrim((string) config('app.url'), '/').'/admin/return');
    $this->actingAs($sam)->withUnencryptedCookie('appearance', 'light')->get($workspace->url().'/machines')
        ->assertSee("const appearance = 'dark'", false)
        ->assertSee("localStorage.setItem('appearance', appearance)", false);
});

test('Ask AI can’t change the saved mode while staff are viewing as someone', function () {
    config()->set('services.groq.key', 'test-key');
    config()->set('services.groq.model', 'openai/gpt-oss-120b');
    Http::fake(['api.groq.com/*' => Http::sequence()
        ->push(appearanceTurn(calls: [['load_tools', ['names' => ['set_appearance_mode']]]]))
        ->push(appearanceTurn(calls: [['set_appearance_mode', ['mode' => 'light']]]))
        ->push(appearanceTurn('That didn’t change.'))]);

    $boss = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $sam = $workspace->owner;
    $sam->forceFill(['appearance' => 'dark'])->save();
    $url = $workspace->url().'/assistant';

    $this->actingAs($boss)->post(viewAsUrl($sam), ['reason' => 'Their dashboard looks wrong']);

    $events = appearanceEvents($this->post($url, ['message' => 'Set my theme to light mode'])->streamedContent());
    $approval = collect($events)->firstWhere('type', 'approval');
    $chat = collect($events)->firstWhere('type', 'chat')['id'];
    $events = appearanceEvents($this->post("{$url}/decide", ['chat' => $chat, 'call' => $approval['id'], 'approve' => true])->streamedContent());

    expect(collect($events)->firstWhere('type', 'result'))->toMatchArray(['id' => $approval['id'], 'ok' => false])
        ->and(collect($events)->firstWhere('type', 'result')['summary'])->toContain('viewing as this person')
        ->and($sam->fresh()->appearance)->toBe('dark');
});

test('set_appearance_mode refuses in a View as whichever way it is called, and API keys and MCP connections, which carry no session, still save', function () {
    $boss = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create(['mcp_call_limit_override' => -1]);
    $sam = $workspace->owner;
    $sam->forceFill(['appearance' => 'dark'])->save();

    // The request a View as runs in: a signed-in session that holds the staff member.
    $request = HttpRequest::create('/');
    $session = app('session')->driver();
    $session->put(Impersonation::KEY, $boss->id);
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    foreach (['assistant', 'mcp', 'api'] as $via) {
        expect(fn () => app(SetAppearanceMode::class)->handle(new McpContext($workspace, $sam, via: $via), ['mode' => 'light']))
            ->toThrow(ToolError::class, 'viewing as this person');
    }
    expect($sam->fresh()->appearance)->toBe('dark');

    app()->instance('request', HttpRequest::create('/'));

    // The REST API, with Sam's own key.
    [, $secret] = McpToken::issueKey($workspace, $sam, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', "Bearer {$secret}")->putJson('/api/v1/me/appearance', ['mode' => 'light'])
        ->assertOk()->assertJsonPath('data.mode', 'light');
    expect($sam->fresh()->appearance)->toBe('light');

    // MCP, with Sam's own key.
    expect(mcpCall($workspace, mcpKey($workspace, $sam), 'set_appearance_mode', ['mode' => 'system'])['data'])->toMatchArray(['mode' => 'system'])
        ->and($sam->fresh()->appearance)->toBe('system');
});
