<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\GroupRoles;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Sso\SsoSession;
use App\Support\Activity\ActivityGroups;
use App\Support\Activity\ActivityLine;
use App\Support\Auth\GoogleTeamAccess;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

function ssoActions(Workspace $workspace): array
{
    return Activity::query()->where('workspace_id', $workspace->id)->orderBy('id')->pluck('action')->all();
}

function ssoAdmin(Workspace $workspace, string $email = 'boss@acme.com'): User
{
    $admin = User::factory()->create(['email' => $email]);
    $workspace->members()->attach($admin, ['role' => 'admin']);

    return $admin;
}

test('setting up a connection is on every plan', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Essential)->create();

    $this->actingAs($workspace->owner)
        ->post(ssoHost($workspace, '/settings/sso'), ['type' => 'oidc'])
        ->assertSessionHasNoErrors();

    expect(WorkspaceSsoConnection::query()->count())->toBe(1);
});

test('an OIDC connection is set up, its issuer checked against discovery, its secret kept hidden', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $this->actingAs($workspace->owner);

    $this->post(ssoHost($workspace, '/settings/sso'), ['type' => 'oidc', 'name' => 'Okta'])->assertSessionHasNoErrors();
    $this->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), [
        'issuer' => SSO_ISSUER.'/',
        'client_id' => 'serveros-client',
        'client_secret' => 'shh-secret',
        'scopes' => 'openid email profile groups',
        'group_attribute' => 'groups',
        'default_role' => 'viewer',
    ])->assertSessionHasNoErrors();

    $connection = ssoConnection($workspace);
    expect($connection->only(['type', 'name', 'issuer', 'client_id', 'client_secret', 'default_role', 'enabled']))->toBe([
        'type' => 'oidc', 'name' => 'Okta', 'issuer' => SSO_ISSUER, 'client_id' => 'serveros-client',
        'client_secret' => 'shh-secret', 'default_role' => 'viewer', 'enabled' => false,
    ])
        ->and($connection->discovery['token_endpoint'])->toBe(SSO_ISSUER.'/token')
        ->and(DB::table('workspace_sso_connections')->value('client_secret'))->not->toContain('shh-secret');

    $this->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['client_secret' => ''])->assertSessionHasNoErrors();
    expect(ssoConnection($workspace)->client_secret)->toBe('shh-secret');

    $this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.connections.0.hasClientSecret', true)
            ->where('sso.connections.0.clientId', 'serveros-client')
            ->missing('sso.connections.0.clientSecret')
            ->where('sso.connections.0.redirectUri', ssoRoot('/sso/callback/'.ssoConnection($workspace)->uid))
            ->where('sso.connections.0.sharedRedirectUri', false)
            ->where('sso.startUrl', ssoRoot('/sso/'.$workspace->slug)));
    expect(json_encode($this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))->viewData('page')))->not->toContain('shh-secret');

    expect(ssoActions($workspace))->toContain('sso.connection_create', 'sso.connection_update');
});

test('an issuer whose discovery says otherwise is refused', function () {
    $workspace = ssoWorkspace();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['issuer' => 'https://other.example.com'])
        ->assertSessionHasErrors('issuer');
});

test('an issuer on a private address or plain http is refused', function (string $issuer) {
    $workspace = ssoWorkspace();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['issuer' => $issuer])
        ->assertSessionHasErrors('issuer');
    Http::assertNothingSent();
})->with(['https://127.0.0.1', 'https://169.254.169.254', 'http://idp.example.com']);

test('turning it on needs it filled in; off, it can’t be while SSO is required', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $this->actingAs($workspace->owner);
    $this->post(ssoHost($workspace, '/settings/sso'), ['type' => 'saml']);

    $this->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid.'/enabled'), ['enabled' => true])->assertSessionHasErrors('enabled');

    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid.'/enabled'), ['enabled' => false])->assertSessionHasErrors('enabled');
    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid))->assertSessionHasErrors('connection');

    $workspace->forceFill(['require_sso' => false])->save();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid.'/enabled'), ['enabled' => false])->assertSessionHasNoErrors();
    expect(ssoConnection($workspace)->enabled)->toBeFalse();
    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid))->assertSessionHasNoErrors();
    expect(WorkspaceSsoConnection::forWorkspace($workspace)->exists())->toBeFalse()
        ->and(ssoActions($workspace))->toContain('sso.connection_disable', 'sso.connection_delete');
});

test('members can’t change SSO', function () {
    $workspace = ssoWorkspace();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid.'/enabled'), ['enabled' => false])->assertForbidden();
    $this->actingAs($member)->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'x', 'role' => 'admin'])->assertForbidden();
});

test('group mappings are added, changed and removed, one per group', function () {
    $workspace = ssoWorkspace();
    $role = $workspace->customRoles()->create(['name' => 'Deployer', 'permissions' => ['manage_machines']]);
    $this->actingAs($workspace->owner);

    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => ' Engineering ', 'role' => 'member'])->assertSessionHasNoErrors();
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'engineering', 'role' => 'admin'])->assertSessionHasErrors('group');
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'deploy', 'role' => "custom:{$role->id}"])->assertSessionHasNoErrors();
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'x', 'role' => 'owner'])->assertSessionHasErrors('role');

    $mapping = WorkspaceSsoRoleMapping::forWorkspace($workspace)->where('group', 'Engineering')->sole();
    $this->put(ssoHost($workspace, "/settings/sso/role-mappings/{$mapping->id}"), ['role' => 'admin'])->assertSessionHasNoErrors();
    expect($mapping->fresh()->role)->toBe('admin');
    $this->delete(ssoHost($workspace, "/settings/sso/role-mappings/{$mapping->id}"))->assertSessionHasNoErrors();

    expect(WorkspaceSsoRoleMapping::forWorkspace($workspace)->pluck('group')->all())->toBe(['deploy'])
        ->and(ssoActions($workspace))->toContain('sso.role_mapping_add', 'sso.role_mapping_update', 'sso.role_mapping_remove');

    $other = ssoWorkspace(domain: 'other.com');
    $theirs = WorkspaceSsoRoleMapping::forWorkspace($other)->create(['group' => 'g', 'role' => 'viewer']);
    $this->delete(ssoHost($workspace, "/settings/sso/role-mappings/{$theirs->id}"))->assertNotFound();
});

test('the most powerful mapped role wins', function () {
    $workspace = ssoWorkspace();
    $deployer = $workspace->customRoles()->create(['name' => 'Deployer', 'permissions' => ['manage_machines']]);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->createMany([
        ['group' => 'everyone', 'role' => 'viewer'],
        ['group' => 'deployers', 'role' => 'viewer', 'custom_role_id' => $deployer->id],
        ['group' => 'eng', 'role' => 'member'],
        ['group' => 'ADMINS', 'role' => 'admin'],
    ]);

    expect(GroupRoles::resolve($workspace, ['everyone'])?->label())->toBe('Viewer')
        ->and(GroupRoles::resolve($workspace, ['everyone', 'deployers'])?->label())->toBe('Deployer')
        ->and(GroupRoles::resolve($workspace, ['deployers', 'eng'])?->label())->toBe('Member')
        ->and(GroupRoles::resolve($workspace, ['eng', ' admins ', 'everyone'])?->label())->toBe('Admin')
        ->and(GroupRoles::resolve($workspace, ['nobody']))->toBeNull()
        ->and(GroupRoles::resolve($workspace, []))->toBeNull();

    $workspace->forceFill(['plan' => Plan::Essential])->save();
    expect(GroupRoles::resolve($workspace->fresh(), ['deployers'])?->label())->toBe('Deployer');
});

test('with roles in sync, a member’s role follows their groups on each sign-in', function () {
    $workspace = ssoWorkspace(connection: ['sync_roles' => true]);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'admins', 'role' => 'admin']);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'readers', 'role' => 'viewer']);

    ssoOidcSignIn($this, $workspace, ['groups' => ['readers']]);
    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    expect($workspace->roleOf($ada)?->value)->toBe('viewer');
    auth()->logout();

    ssoOidcSignIn($this, $workspace, ['groups' => ['admins']]);
    expect($workspace->roleOf($ada)?->value)->toBe('admin');
    $line = Activity::query()->where('action', 'member.role')->sole();
    expect($line->meta)->toMatchArray(['via' => 'sso_sync', 'role' => 'Admin', 'from' => 'Viewer'])
        ->and(ActivityLine::describe($line, true)['verb'])->toBe('got the Admin role from their SSO groups');
    auth()->logout();

    ssoOidcSignIn($this, $workspace, ['groups' => []]);
    expect($workspace->roleOf($ada)?->value)->toBe('member');
});

test('without sync, a member keeps the role they have', function () {
    $workspace = ssoWorkspace();
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'admins', 'role' => 'admin']);

    ssoOidcSignIn($this, $workspace);
    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    auth()->logout();
    ssoOidcSignIn($this, $workspace, ['groups' => ['admins']]);

    expect($workspace->roleOf($ada)?->value)->toBe('member')
        ->and(Activity::query()->where('action', 'member.role')->exists())->toBeFalse();
});

test('the owner is never demoted by their groups', function () {
    $workspace = ssoWorkspace(connection: ['sync_roles' => true]);
    $workspace->owner->forceFill(['email' => 'ada@acme.com'])->save();
    ssoConnection($workspace)->identities()->create(['user_id' => $workspace->owner_id, 'subject' => 'idp-user-1', 'email' => 'ada@acme.com']);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'readers', 'role' => 'viewer']);

    ssoOidcSignIn($this, $workspace, ['groups' => ['readers']])->assertRedirect($workspace->url());

    $this->assertAuthenticatedAs($workspace->owner);
    expect($workspace->roleOf($workspace->owner)?->value)->toBe('owner');
});

test('a test sign-in shows what came back and changes nothing', function () {
    $workspace = ssoWorkspace(connection: ['tested_at' => null, 'enabled' => false]);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'admins', 'role' => 'admin']);
    $admin = ssoAdmin($workspace);
    $this->actingAs($admin);

    $result = ssoOidcSignIn($this, $workspace, ['email' => 'new.person@acme.com', 'sub' => 'new-sub', 'groups' => ['admins']], '?test=1');

    $location = (string) $result->headers->get('Location');
    expect($location)->toStartWith($workspace->url().'/settings/security?sso_test=');
    $this->assertAuthenticatedAs($admin);
    expect(User::query()->where('email', 'new.person@acme.com')->exists())->toBeFalse()
        ->and(SsoIdentity::query()->count())->toBe(0)
        ->and(ssoConnection($workspace)->tested_at)->not->toBeNull()
        ->and(ssoActions($workspace))->toContain('sso.connection_test');

    $this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security?'.parse_url($location, PHP_URL_QUERY)))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.test.ok', true)
            ->where('sso.test.email', 'new.person@acme.com')
            ->where('sso.test.groups', ['admins'])
            ->where('sso.test.role', 'Admin')
            ->where('sso.test.domainVerified', true)
            ->where('sso.test.linked', false));

    $this->actingAs($workspace->owner)
        ->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security?'.parse_url($location, PHP_URL_QUERY)))
        ->assertInertia(fn (Assert $page) => $page->where('sso.test', null));
});

test('a failed test sign-in says why', function () {
    $workspace = ssoWorkspace(connection: ['tested_at' => null]);
    $this->actingAs($workspace->owner);

    $result = ssoOidcSignIn($this, $workspace, ['aud' => 'wrong'], '?test=1');

    $this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security?'.parse_url((string) $result->headers->get('Location'), PHP_URL_QUERY)))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.test.ok', false)
            ->where('sso.test.detail', 'aud doesn’t include the client ID.'));
    expect(ssoConnection($workspace)->tested_at)->toBeNull();
});

test('a test sign-in the token endpoint turns down shows its error code, not its description, which can repeat the client secret', function () {
    $workspace = ssoWorkspace(connection: ['tested_at' => null, 'client_secret' => 'fake-oidc-client-secret-for-tests']);
    $this->actingAs($workspace->owner);
    $start = $this->get(ssoRoot('/sso/'.$workspace->slug.'?test=1'));
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $params);
    Http::swap(new HttpFactory);
    Http::fake([SSO_ISSUER.'/token' => Http::response(['error' => 'invalid_client', 'error_description' => 'client secret fake-oidc-client-secret-for-tests is wrong'], 401)]);

    $result = $this->get($params['redirect_uri'].'?'.http_build_query(['state' => $params['state'], 'code' => 'the-code']));

    $this->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security?'.parse_url((string) $result->headers->get('Location'), PHP_URL_QUERY)))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.test.ok', false)
            ->where('sso.test.detail', 'Token endpoint answered 401: invalid_client.'));
});

test('only people who manage settings can run a test', function () {
    $workspace = ssoWorkspace();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->get(ssoRoot('/sso/'.$workspace->slug.'?test=1'))->assertForbidden();
});

test('requiring SSO needs a tested connection, and the person turning it on signed in with it or the owner', function () {
    $workspace = ssoWorkspace(connection: ['tested_at' => null]);
    $admin = ssoAdmin($workspace);

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])->assertSessionHasErrors('require');
    ssoConnection($workspace)->forceFill(['tested_at' => now()])->save();

    $this->actingAs($admin)->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])->assertSessionHasErrors('require');

    $this->actingAs($admin)
        ->withSession([GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => ssoConnection($workspace)->id])
        ->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])
        ->assertSessionHasNoErrors();
    expect($workspace->fresh()->require_sso)->toBeTrue()
        ->and(ssoActions($workspace))->toContain('sso.require_on');

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/require-sso'), ['require' => false])->assertSessionHasNoErrors();
    expect($workspace->fresh()->require_sso)->toBeFalse();
});

test('requiring SSO can’t be on alongside Require Google sign-in', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_google_sign_in' => true])->save();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])->assertSessionHasErrors('require');

    $workspace->forceFill(['require_google_sign_in' => false, 'require_sso' => true])->save();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/require-google'), ['require' => true])->assertSessionHasErrors('require');
});

test('when SSO is required, a password session is sent through SSO', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    $member = User::factory()->create(['email' => 'ada@acme.com']);
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'password'])
        ->get(ssoHost($workspace, '/settings/members'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/SsoRequired')
            ->where('workspace', $workspace->name)
            ->where('provider', 'Acme IdP'));

    $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'password'])
        ->getJson(ssoHost($workspace, '/settings/members'))
        ->assertForbidden()
        ->assertJsonPath('code', 'sso_required');

    $other = ssoWorkspace(domain: 'other.com');
    $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => ssoConnection($other)->id])
        ->get(ssoHost($workspace, '/settings/members'))
        ->assertInertia(fn (Assert $page) => $page->component('auth/SsoRequired'));

    $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => ssoConnection($workspace)->id])
        ->get(ssoHost($workspace, '/settings/members'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('workspace/settings/Members'));
});

test('the owner always gets in when SSO is required', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();

    $this->actingAs($workspace->owner)
        ->withSession([GoogleTeamAccess::VIA => 'password'])
        ->get(ssoHost($workspace, '/settings/members'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('workspace/settings/Members'));
});

test('a real SSO sign-in passes the requirement', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();

    ssoOidcSignIn($this, $workspace)->assertRedirect($workspace->url());

    $this->get(ssoHost($workspace, '/settings/members'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/settings/Members'));
});

test('“Continue with SSO” signs out and starts SSO for the workspace', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    $member = User::factory()->create(['email' => 'ada@acme.com']);
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'password'])
        ->post(ssoHost($workspace, '/sign-in/sso'), [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', ssoConnection($workspace)->connectionStartUrl());

    $this->assertGuest();
    expect(session('url.intended'))->toBe($workspace->url());
});

test('a password sign-in on a domain that requires SSO is sent to SSO', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    User::factory()->create(['email' => 'ada@acme.com', 'password' => 'secret-password-1']);

    $this->post(ssoRoot('/login'), ['email' => 'ada@acme.com', 'password' => 'secret-password-1'])
        ->assertSessionHasErrors(['email' => "{$workspace->name} signs in with SSO."])
        ->assertSessionHas('sso_steer', ['workspace' => $workspace->name, 'url' => ssoConnection($workspace)->connectionStartUrl()]);
    $this->assertGuest();

    $this->post(ssoRoot('/login'), ['email' => 'ada@acme.com', 'password' => 'wrong'])
        ->assertSessionHasErrors(['email' => __('auth.failed')])
        ->assertSessionMissing('sso_steer');
});

test('the owner can still sign in with a password', function () {
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    $workspace->owner->forceFill(['email' => 'founder@acme.com', 'password' => bcrypt('secret-password-1')])->save();

    $this->post(ssoRoot('/login'), ['email' => 'founder@acme.com', 'password' => 'secret-password-1'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($workspace->owner);
});

test('Google sign-in on a domain that requires SSO is sent to SSO too, and no account is made', function () {
    config()->set('services.google.client_id', 'id');
    config()->set('services.google.client_secret', 'secret');
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => true])->save();
    $account = (new SocialiteUser)
        ->setRaw(['email_verified' => true, 'hd' => 'acme.com'])
        ->map(['id' => 'g-1', 'name' => 'Ada', 'nickname' => 'ada', 'email' => 'ada@acme.com', 'avatar' => null]);
    $driver = Mockery::mock(Provider::class);
    $driver->shouldReceive('user')->andReturn($account);
    $socialite = Mockery::mock(Factory::class);
    $socialite->shouldReceive('driver')->with('google')->andReturn($driver);
    Socialite::swap($socialite);

    $this->get(ssoRoot('/auth/google/callback'))
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', "{$workspace->name} signs in with SSO.")
        ->assertSessionHas('sso_steer');

    $this->assertGuest();
    expect(User::query()->where('email', 'ada@acme.com')->exists())->toBeFalse();
});

test('without the requirement, passwords work as before', function () {
    ssoWorkspace();
    $ada = User::factory()->create(['email' => 'ada@acme.com', 'password' => 'secret-password-1']);

    $this->post(ssoRoot('/login'), ['email' => 'ada@acme.com', 'password' => 'secret-password-1'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($ada);
});

test('an email on a domain with SSO finds it', function () {
    $workspace = ssoWorkspace();

    $this->post(ssoRoot('/sso/discover'), ['email' => 'Ada@Acme.com'], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', ssoConnection($workspace)->connectionStartUrl().'&email=ada%40acme.com');
});

test('an unknown domain, or one without SSO on, gets the same answer', function (string $email) {
    $workspace = ssoWorkspace();
    ssoConnection($workspace)->forceFill(['enabled' => false])->save();
    $google = Workspace::factory()->onPlan(Plan::Business)->create();
    $google->emailDomains()->create(['domain' => 'nosso.com'])->forceFill(['verified_at' => now()])->save();

    $this->post(ssoRoot('/sso/discover'), ['email' => $email])
        ->assertSessionHasErrors(['sso_email' => 'We couldn’t find SSO for that email. Sign in another way, or ask your admin.']);
})->with(['ada@acme.com', 'someone@nosso.com', 'someone@unknown.com']);

test('finding SSO by email is rate limited', function () {
    foreach (range(1, 10) as $_) {
        $this->post(ssoRoot('/sso/discover'), ['email' => "x{$_}@unknown.com"])->assertRedirect();
    }

    $this->post(ssoRoot('/sso/discover'), ['email' => 'x@unknown.com'])->assertStatus(429);
});

test('every SSO action reads as a sentence and sits under Security', function () {
    foreach (['sso.connection_create', 'sso.connection_update', 'sso.connection_delete', 'sso.connection_enable', 'sso.connection_disable', 'sso.connection_test', 'sso.require_on', 'sso.require_off', 'sso.role_mapping_add', 'sso.role_mapping_update', 'sso.role_mapping_remove', 'sso.identity_link', 'sso.identities_reset'] as $action) {
        $line = ActivityLine::describe(new Activity(['action' => $action, 'meta' => ['role' => 'Admin', 'ok' => true]]), true);
        expect($line['verb'])->not->toBe($action)
            ->and(ActivityGroups::of($action))->toBe('security');
    }

    $join = ActivityLine::describe(new Activity(['action' => 'member.join', 'meta' => ['role' => 'Member', 'via' => 'sso']]), true);
    expect($join['after'])->toBe('as Member, signed in with SSO');
});
