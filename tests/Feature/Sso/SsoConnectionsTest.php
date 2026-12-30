<?php

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmailDomain;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SamlMetadataRefresher;
use App\Sso\SsoException;
use App\Sso\SsoHttp;
use App\Sso\SsoSession;
use App\Support\Activity\ActivityGroups;
use App\Support\Activity\ActivityLine;
use App\Support\Auth\GoogleTeamAccess;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

/** @return array{0: Workspace, 1: WorkspaceSsoConnection, 2: WorkspaceSsoConnection} */
function twoConnections(): array
{
    $workspace = ssoWorkspace();
    $oidc = ssoConnection($workspace);
    $io = $workspace->emailDomains()->create(['domain' => 'acme.io']);
    $io->forceFill(['verified_at' => now()])->save();
    $saml = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'saml', 'name' => 'Okta']);
    $saml->forceFill([
        'enabled' => true,
        'tested_at' => now(),
        'idp_entity_id' => SSO_IDP_ENTITY,
        'idp_sso_url' => 'https://idp.example.com/saml/sso',
        'idp_certificates' => [ssoCertBody(ssoSamlKeys())],
        'sp_encryption_certificate' => ssoSpEncryptionKeys()['cert'],
        'sp_encryption_private_key' => ssoSpEncryptionKeys()['key'],
        'require_encrypted_assertions' => false,
    ])->save();
    $saml->domains()->attach($io);

    return [$workspace->refresh(), $oidc, $saml];
}

test('finding SSO by email picks the connection for the email’s domain', function () {
    [, $oidc, $saml] = twoConnections();

    $this->post(ssoRoot('/sso/discover'), ['email' => 'grace@acme.io'], ['X-Inertia' => 'true'])
        ->assertHeader('X-Inertia-Location', $saml->connectionStartUrl().'&email=grace%40acme.io');
    $this->post(ssoRoot('/sso/discover'), ['email' => 'ada@acme.com'], ['X-Inertia' => 'true'])
        ->assertHeader('X-Inertia-Location', $oidc->connectionStartUrl().'&email=ada%40acme.com');
});

test('the workspace’s SSO link asks which connection, unless an email or connection says', function () {
    [$workspace, , $saml] = twoConnections();

    $this->get(ssoRoot('/sso/'.$workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/SsoChooser')
            ->where('workspace', $workspace->name)
            ->where('connections', [
                ['name' => 'Acme IdP', 'url' => ssoConnection($workspace)->connectionStartUrl()],
                ['name' => 'Okta', 'url' => $saml->connectionStartUrl()],
            ]));

    expect((string) $this->get(ssoRoot('/sso/'.$workspace->slug.'?email=grace@acme.io'))->headers->get('Location'))->toStartWith('https://idp.example.com/saml/sso?SAMLRequest=')
        ->and((string) $this->get(ssoRoot('/sso/'.$workspace->slug.'?login_hint=ada@acme.com'))->headers->get('Location'))->toStartWith(SSO_ISSUER.'/authorize?')
        ->and((string) $this->get($saml->connectionStartUrl())->headers->get('Location'))->toStartWith('https://idp.example.com/saml/sso?SAMLRequest=');
});

test('a connection signs in only emails on its own domains', function () {
    [$workspace, , $saml] = twoConnections();

    [$requestId, $relay] = ssoSamlStart($this, $workspace, '?connection='.$saml->uid);
    ssoSamlPost($this, $saml, ssoSamlResponse($saml, ['inResponseTo' => $requestId]), $relay)
        ->assertRedirect(ssoRoot('/login'))
        ->assertSessionHas('oauth_error', fn (string $m) => str_contains($m, 'isn’t on a domain Okta signs in for'));
    $this->assertGuest();

    [$requestId, $relay] = ssoSamlStart($this, $workspace, '?connection='.$saml->uid);
    ssoSamlPost($this, $saml, ssoSamlResponse($saml, ['inResponseTo' => $requestId, 'nameId' => 'grace@acme.io', 'email' => 'grace@acme.io']), $relay)
        ->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs(User::query()->where('email', 'grace@acme.io')->sole());
});

test('a session from any of the workspace’s connections passes Require SSO, and identities stay per connection', function () {
    [$workspace, $oidc, $saml] = twoConnections();
    $workspace->forceFill(['require_sso' => true])->save();
    $member = User::factory()->create(['email' => 'ada@acme.com']);
    $workspace->members()->attach($member, ['role' => 'member']);

    foreach ([$oidc, $saml] as $connection) {
        $this->actingAs($member)
            ->withSession([GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => $connection->id])
            ->get(ssoHost($workspace, '/settings/members'))
            ->assertInertia(fn (Assert $page) => $page->component('workspace/settings/Members'));
    }

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$oidc->uid}/enabled"), ['enabled' => false])->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$saml->uid}/enabled"), ['enabled' => false])->assertSessionHasErrors('enabled');
    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/sso/{$saml->uid}"))->assertSessionHasErrors('connection');
});

test('a domain belongs to one connection at most', function () {
    [$workspace, $oidc, $saml] = twoConnections();
    $io = $workspace->emailDomains()->where('domain', 'acme.io')->sole();
    $other = ssoWorkspace(domain: 'other.com')->emailDomains()->sole();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, "/settings/sso/{$oidc->uid}"), ['domains' => [$io->id]])
        ->assertSessionHasErrors(['domains' => 'acme.io already signs in through Okta.']);
    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, "/settings/sso/{$oidc->uid}"), ['domains' => [$other->id]])
        ->assertSessionHasErrors('domains');

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$saml->uid}"), ['domains' => []])->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$oidc->uid}"), ['domains' => [$io->id, $oidc->domains()->first()->id]])->assertSessionHasNoErrors();
    expect($oidc->fresh()->servedDomains())->toBe(['acme.com', 'acme.io'])
        ->and($saml->fresh()->servedDomains())->toBe([])
        ->and(Activity::query()->where('action', 'sso.connection_update')->latest('id')->first()->meta['changed'])->toBe(['domains']);
});

test('a new connection takes the verified domains no other connection has', function () {
    $workspace = ssoWorkspace();
    $io = $workspace->emailDomains()->create(['domain' => 'acme.io']);
    $io->forceFill(['verified_at' => now()])->save();
    $workspace->emailDomains()->create(['domain' => 'unverified.com']);

    $this->actingAs($workspace->owner)->post(ssoHost($workspace, '/settings/sso'), ['type' => 'oidc', 'name' => 'Second'])->assertSessionHasNoErrors();

    expect(WorkspaceSsoConnection::forWorkspace($workspace)->where('name', 'Second')->sole()->servedDomains())->toBe(['acme.io'])
        ->and(WorkspaceSsoConnection::forWorkspace($workspace)->count())->toBe(2);
});

test('the settings page lists every connection with its domains, and which connection each domain uses', function () {
    [$workspace, $oidc, $saml] = twoConnections();

    $this->actingAs($workspace->owner)->withSession(['auth.password_confirmed_at' => time()])->get(ssoHost($workspace, '/settings/security'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('sso.connections', 2)
            ->where('sso.connections.0.uid', $oidc->uid)
            ->where('sso.connections.0.domainNames', ['acme.com'])
            ->where('sso.connections.1.domainNames', ['acme.io'])
            ->where('sso.connections.1.slsUrl', ssoRoot("/sso/saml/{$saml->uid}/sls"))
            ->where('sso.backchannelLogoutUrl', ssoRoot('/sso/oidc/backchannel-logout'))
            ->where('sso.postLogoutRedirectUri', ssoRoot('/login'))
            ->where('sso.domains.1.connection', $saml->uid));
});

test('another workspace’s connection isn’t this one’s to change', function () {
    $workspace = ssoWorkspace();
    $theirs = ssoConnection(ssoWorkspace(domain: 'other.com'));

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, "/settings/sso/{$theirs->uid}"), ['name' => 'Mine'])->assertNotFound();
    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/sso/{$theirs->uid}"))->assertNotFound();
});

test('an admin can unlink someone’s SSO identity; their next sign-in links again by email', function () {
    $workspace = ssoWorkspace();
    ssoOidcSignIn($this, $workspace);
    auth()->logout();
    $identity = SsoIdentity::query()->sole();
    $ada = $identity->user;

    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/sso/identities/{$identity->id}"))->assertSessionHasNoErrors();

    expect(SsoIdentity::query()->count())->toBe(0)
        ->and($workspace->hasMember($ada))->toBeTrue();
    $line = Activity::query()->where('action', 'sso.identity_unlink')->sole();
    expect($line->subject)->toBe($ada->name)
        ->and($line->meta)->toMatchArray(['connection' => 'Acme IdP', 'email' => 'ada@acme.com'])
        ->and(ActivityLine::describe($line, true)['verb'])->toBe('unlinked the SSO sign-in of')
        ->and(ActivityGroups::of('sso.identity_unlink'))->toBe('security');
    auth()->logout();

    ssoOidcSignIn($this, $workspace, ['sub' => 'idp-user-2']);
    $this->assertAuthenticatedAs($ada);
    expect(SsoIdentity::query()->sole()->subject)->toBe('idp-user-2');
});

test('unlinking is for the workspace’s own identities and its managers', function () {
    $workspace = ssoWorkspace();
    $other = ssoWorkspace(domain: 'other.com');
    ssoOidcSignIn($this, $other, ['email' => 'x@other.com']);
    auth()->logout();
    $theirs = SsoIdentity::query()->sole();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($workspace->owner)->delete(ssoHost($workspace, "/settings/sso/identities/{$theirs->id}"))->assertNotFound();
    $this->actingAs($member)->delete(ssoHost($workspace, "/settings/sso/identities/{$theirs->id}"))->assertForbidden();
    expect(SsoIdentity::query()->count())->toBe(1);
});

function ownHttpFakes(): void
{
    Http::swap(new HttpFactory(app('events')));
}

function metadataXml(array $certs, string $entity = SSO_IDP_ENTITY): string
{
    $descriptors = implode('', array_map(fn ($c) => '<md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>'.$c.'</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>', $certs));

    return '<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="'.$entity.'"><md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
        .$descriptors
        .'<md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://idp.example.com/saml/slo"/>'
        .'<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://idp.example.com/saml/sso"/>'
        .'</md:IDPSSODescriptor></md:EntityDescriptor>';
}

test('the daily metadata refresh picks up new certificates and notes only real changes', function () {
    $workspace = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $connection = ssoConnection($workspace);
    ownHttpFakes();
    $GLOBALS['metadata'] = metadataXml([ssoCertBody(ssoSamlKeys()), ssoCertBody(ssoSamlKeys('next'))]);
    Http::fake(['https://idp.example.com/metadata' => fn () => Http::response($GLOBALS['metadata'])]);

    $this->artisan('sso:refresh-metadata')->assertSuccessful();
    $connection->refresh();
    expect($connection->idp_certificates)->toBe([ssoCertBody(ssoSamlKeys()), ssoCertBody(ssoSamlKeys('next'))])
        ->and($connection->idp_slo_url)->toBe('https://idp.example.com/saml/slo')
        ->and($connection->idp_metadata_refreshed_at)->not->toBeNull();
    $line = Activity::query()->where('action', 'sso.metadata_certificates_changed')->sole();
    expect($line->meta['added'])->toHaveCount(1)
        ->and($line->meta['removed'])->toBe([])
        ->and($line->user_id)->toBeNull();

    $this->artisan('sso:refresh-metadata')->assertSuccessful();
    expect(Activity::query()->where('action', 'sso.metadata_certificates_changed')->count())->toBe(1);
});

test('a certificate the daily refresh brings in unlinks the accounts that have their own way in', function () {
    $workspace = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $connection = ssoConnection($workspace);
    $owner = $workspace->owner;
    $connection->identities()->create(['user_id' => $owner->id, 'subject' => 'boss', 'email' => $owner->email]);
    $made = User::factory()->withoutPassword()->create(['email' => 'ada@acme.com']);
    $connection->identities()->create(['user_id' => $made->id, 'subject' => 'ada@acme.com', 'email' => 'ada@acme.com']);
    ownHttpFakes();
    $GLOBALS['metadata'] = metadataXml([ssoCertBody(ssoSamlKeys())]);
    Http::fake(['https://idp.example.com/metadata' => fn () => Http::response($GLOBALS['metadata'])]);

    $this->artisan('sso:refresh-metadata')->assertSuccessful();
    expect($connection->identities()->count())->toBe(2);

    $GLOBALS['metadata'] = metadataXml([ssoCertBody(ssoSamlKeys('next'))]);
    $this->artisan('sso:refresh-metadata')->assertSuccessful();

    expect($connection->refresh()->idp_certificates)->toBe([ssoCertBody(ssoSamlKeys('next'))])
        ->and($connection->identities()->pluck('user_id')->all())->toBe([$made->id]);
    $line = Activity::query()->where('action', 'sso.identities_reset')->sole();
    expect($line->meta)->toBe(['count' => 1])
        ->and($line->user_id)->toBeNull();
});

test('when the metadata can’t be read, the saved copy stays and the log hears it once', function () {
    $workspace = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $connection = ssoConnection($workspace);
    $before = $connection->idp_certificates;
    ownHttpFakes();
    $GLOBALS['metadataStatus'] = 500;
    Http::fake(['https://idp.example.com/metadata' => fn () => Http::response($GLOBALS['metadataStatus'] === 200 ? metadataXml($before) : 'down', $GLOBALS['metadataStatus'])]);

    $refresher = app(SamlMetadataRefresher::class);
    expect($refresher->refresh($connection))->toBe('failed')
        ->and($refresher->refresh($connection->fresh()))->toBe('failed');
    $connection->refresh();
    expect($connection->idp_certificates)->toBe($before)
        ->and($connection->idp_metadata_error)->not->toBeNull()
        ->and(Activity::query()->where('action', 'sso.metadata_refresh_failed')->count())->toBe(1);

    $GLOBALS['metadataStatus'] = 200;
    expect($refresher->refresh($connection))->toBe('unchanged')
        ->and($connection->fresh()->idp_metadata_error)->toBeNull();
    $GLOBALS['metadataStatus'] = 500;
    $refresher->refresh($connection->fresh());
    expect(Activity::query()->where('action', 'sso.metadata_refresh_failed')->count())->toBe(2);
});

test('metadata that now describes another IdP is refused, the saved copy kept', function () {
    $workspace = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $connection = ssoConnection($workspace);
    ownHttpFakes();
    Http::fake(['https://idp.example.com/metadata' => Http::response(metadataXml([ssoCertBody(ssoSamlKeys('mallory'))], 'https://evil.example.com'))]);

    expect(app(SamlMetadataRefresher::class)->refresh($connection))->toBe('failed')
        ->and($connection->fresh()->idp_certificates)->toBe([ssoCertBody(ssoSamlKeys())])
        ->and($connection->fresh()->idp_metadata_error)->toContain('different identity provider');
});

test('the refresh replaces a logout URL from the metadata, never one typed in', function () {
    $workspace = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $connection = ssoConnection($workspace);
    ownHttpFakes();
    Http::fake(['https://idp.example.com/metadata' => fn () => Http::response($GLOBALS['metadata'])]);

    $GLOBALS['metadata'] = metadataXml([ssoCertBody(ssoSamlKeys())]);
    app(SamlMetadataRefresher::class)->refresh($connection);
    expect($connection->fresh()->idp_slo_url)->toBe('https://idp.example.com/saml/slo');

    $GLOBALS['metadata'] = str_replace('/saml/slo', '/saml/logout', metadataXml([ssoCertBody(ssoSamlKeys())]));
    app(SamlMetadataRefresher::class)->refresh($connection->fresh());
    expect($connection->fresh()->idp_slo_url)->toBe('https://idp.example.com/saml/logout');

    $connection->fresh()->forceFill(['idp_slo_url' => 'https://idp.example.com/custom-logout'])->save();
    app(SamlMetadataRefresher::class)->refresh($connection->fresh());
    expect($connection->fresh()->idp_slo_url)->toBe('https://idp.example.com/custom-logout');
});

test('one connection failing doesn’t stop the refresh for the rest', function () {
    $first = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata']);
    $second = ssoWorkspace('saml', ['idp_metadata_url' => 'https://idp.example.com/metadata'], domain: 'other.com');
    $seen = [];
    app()->instance(SamlMetadataRefresher::class, new class($seen) extends SamlMetadataRefresher
    {
        public function __construct(public array &$seen) {}

        public function refresh(WorkspaceSsoConnection $connection): string
        {
            $this->seen[] = $connection->id;
            if (count($this->seen) === 1) {
                throw new RuntimeException('Boom');
            }

            return 'unchanged';
        }
    });

    $this->artisan('sso:refresh-metadata')->assertSuccessful()->expectsOutputToContain('1 failed');

    expect($seen)->toHaveCount(2);
});

test('answers bigger than 1 MB are refused, and no proxy from the environment is used', function () {
    ownHttpFakes();
    $options = null;
    Http::fake(function (HttpRequest $request, array $o) use (&$options) {
        $options = $o;

        return Http::response(str_repeat('x', SsoHttp::MAX_BYTES + 1));
    });

    expect(fn () => SsoHttp::get('https://idp.example.com/metadata'))->toThrow(SsoException::class, 'more than ServerOS reads')
        ->and($options['proxy'])->toBe('')
        ->and($options['progress'])->toBeCallable();
    expect(fn () => $options['progress'](SsoHttp::MAX_BYTES + 1, 0))->toThrow(SsoException::class);
});

test('the refresh is scheduled daily', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('sso:refresh-metadata');
});

test('private, loopback, link-local and reserved addresses aren’t public', function (string $ip, bool $public) {
    expect(SsoHttp::isPublic($ip))->toBe($public);
})->with([
    ['93.184.216.34', true], ['2606:2800:220:1:248:1893:25c8:1946', true],
    ['10.1.2.3', false], ['172.16.0.1', false], ['192.168.1.1', false], ['127.0.0.1', false], ['0.0.0.0', false],
    ['169.254.169.254', false], ['100.64.0.1', false], ['100.127.255.254', false], ['198.18.0.1', false], ['224.0.0.1', false],
    ['::1', false], ['fe80::1', false], ['fd00::1', false], ['::ffff:127.0.0.1', false], ['64:ff9b::7f00:1', false],
    ['::127.0.0.1', false], ['::a9fe:a9fe', false], ['::5db8:d822', false],
]);

test('a host that resolves to any private address is refused before anything is sent', function (array $addresses) {
    ownHttpFakes();
    ssoFakeDns(['idp.example.com' => $addresses]);
    Http::fake();

    expect(SsoHttp::problemWith('https://idp.example.com/.well-known/openid-configuration'))->not->toBeNull();
    Http::assertNothingSent();
})->with([
    'private' => [['10.0.0.5']],
    'public and private' => [['93.184.216.34', '10.0.0.5']],
    'metadata service' => [['169.254.169.254']],
    'nothing' => [[]],
]);

test('requests connect to the address that was checked', function () {
    ownHttpFakes();
    ssoFakeDns(['idp.example.com' => ['93.184.216.40']]);
    $seen = null;
    Http::fake(function (HttpRequest $request, array $options) use (&$seen) {
        $seen = $options['curl'][CURLOPT_RESOLVE] ?? null;

        return Http::response(['ok' => true]);
    });

    SsoHttp::get('https://idp.example.com/jwks');

    expect($seen)->toBe(['idp.example.com:443:93.184.216.40']);
});

test('a redirect to a private address isn’t followed', function () {
    ownHttpFakes();
    ssoFakeDns(['idp.example.com' => ['93.184.216.40'], 'internal.example.com' => ['10.0.0.1']]);
    Http::fake([
        'https://idp.example.com/*' => Http::response('', 302, ['Location' => 'https://internal.example.com/secret']),
        '*' => Http::response('secret'),
    ]);

    expect(fn () => SsoHttp::get('https://idp.example.com/metadata'))->toThrow(SsoException::class);
    Http::assertSentCount(1);
});

test('a redirect to a public address is followed, pinned too', function () {
    ownHttpFakes();
    ssoFakeDns(['idp.example.com' => ['93.184.216.40'], 'cdn.example.com' => ['93.184.216.41']]);
    $pins = [];
    Http::fake(function (HttpRequest $request, array $options) use (&$pins) {
        $pins[] = $options['curl'][CURLOPT_RESOLVE][0] ?? null;

        return str_contains($request->url(), 'idp.example.com')
            ? Http::response('', 301, ['Location' => 'https://cdn.example.com/metadata.xml'])
            : Http::response('<xml/>');
    });

    expect(SsoHttp::get('https://idp.example.com/metadata')->body())->toBe('<xml/>')
        ->and($pins)->toBe(['idp.example.com:443:93.184.216.40', 'cdn.example.com:443:93.184.216.41']);
});

test('SAML metadata on a private address is refused from the settings page', function () {
    $workspace = ssoWorkspace('saml');
    ownHttpFakes();
    ssoFakeDns(['metadata.internal' => ['192.168.0.10']]);
    Http::fake();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['idp_metadata_url' => 'https://metadata.internal/saml'])
        ->assertSessionHasErrors('idp_metadata_url');
    Http::assertNothingSent();
});

test('SSO_ALLOW_INSECURE_URLS lets a local IdP through, unpinned', function () {
    config()->set('sso.allow_insecure_urls', true);

    expect(SsoHttp::problemWith('http://localhost:8080/realms/test'))->toBeNull()
        ->and(SsoHttp::target('http://localhost:8080/realms/test'))->toBeNull();
});

test('SSO and SCIM keep working while the site is coming soon', function () {
    config()->set('serveros.coming_soon', true);
    $workspace = ssoWorkspace();

    expect((string) $this->get(ssoRoot('/sso/'.$workspace->slug))->headers->get('Location'))->toStartWith(SSO_ISSUER.'/authorize?');
    $this->post(ssoRoot('/sso/discover'), ['email' => 'ada@acme.com'], ['X-Inertia' => 'true'])->assertStatus(409);
    $this->post(ssoRoot('/sso/oidc/backchannel-logout'), ['logout_token' => 'a.b.c'])->assertStatus(400);
    $this->getJson(ssoRoot('/scim/v2/'.$workspace->id.'/ServiceProviderConfig'))->assertStatus(401);
});

test('connections made before there could be several serve all their workspace’s verified domains', function () {
    $workspace = Workspace::factory()->create();
    $a = $workspace->emailDomains()->create(['domain' => 'one.com']);
    $a->forceFill(['verified_at' => now()])->save();
    $b = $workspace->emailDomains()->create(['domain' => 'two.com']);
    $b->forceFill(['verified_at' => now()])->save();
    $workspace->emailDomains()->create(['domain' => 'pending.com']);
    $connection = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'oidc', 'name' => 'Old']);

    $migration = require __DIR__.'/../../../database/migrations/2026_11_21_000000_complete_sso.php';
    $migration->down();
    $migration->up();

    expect(WorkspaceSsoConnection::query()->find($connection->id)->servedDomains())->toBe(['one.com', 'two.com'])
        ->and(WorkspaceEmailDomain::query()->count())->toBe(3);
});
