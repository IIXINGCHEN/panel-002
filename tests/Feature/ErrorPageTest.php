<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;

test('unknown pages get our 404, with the right way back', function () {
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->component('errors/Error')
            ->where('status', 404)
            ->where('home.label', 'Go to the homepage'));

    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->get($workspace->url().'/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->where('home.label', 'Back to dashboard')
            ->where('home.href', '/'.$workspace->slug)
            ->where('workspace', '/'.$workspace->slug));

    // Someone else's workspace is no way back: its own address wouldn't open either.
    $other = Workspace::factory()->create();
    $this->get($other->url().'/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page
            ->where('home.href', '/dashboard')
            ->where('workspace', null));

    $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
});

test('the error page and suspended accounts name this install’s support address', function () {
    config()->set('mail.support.address', 'help@example.com');

    $this->get('/no-such-page')->assertInertia(fn (Assert $page) => $page->where('support', 'help@example.com'));

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['suspended_at' => now()])->save();
    $this->actingAs($workspace->owner)->get('/dashboard')
        ->assertSessionHas('status', 'This account has been suspended. If you think that’s a mistake, email help@example.com.');
});

test('an error page an extension rendered is left as it is', function () {
    app(Extensions::class)->addExceptionRenderer(
        fn (Throwable $e, Request $request) => $request->is('made-by-an-extension') ? response('The extension’s own page.', 404) : null,
    );

    $this->get('/made-by-an-extension')->assertNotFound()->assertSee('The extension’s own page.');
    $this->get('/not-the-extensions')->assertNotFound()->assertDontSee('The extension’s own page.');
});

test('an address no page has still knows who is signed in', function () {
    $workspace = Workspace::factory()->create();
    $path = $workspace->url().'/no-such-page';

    expect(app('router')->getRoutes()->match(Request::create($path))->gatherMiddleware())->toContain('web');
    $this->get($path)->assertNotFound();
    $this->getJson($path)->assertNotFound();
});

test('an address no page has is a 404 whatever the request, not a wrong method', function (string $method) {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);

    $this->actingAs($user)->json($method, $workspace->url().'/no/such/page')->assertNotFound();
})->with(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
