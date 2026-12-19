<?php

use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('serveros.com sends What’s new to its own changelog and feed', function () {
    config(['serveros.edition' => 'cloud', 'app.url' => 'https://serveros.test/']);
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)
        ->get($workspace->url())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelogLinks.page', 'https://serveros.test/changelog')
            ->where('changelogLinks.feed', 'https://serveros.test/changelog/rss'));
});

test('a self-hosted install sends What’s new to the latest release and the releases feed on GitHub', function () {
    config(['serveros.edition' => 'self-hosted', 'app.url' => 'https://panel.example.test']);
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)
        ->get($workspace->url())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelogLinks.page', 'https://github.com/serveroshq/panel/releases/latest')
            ->where('changelogLinks.feed', 'https://github.com/serveroshq/panel/releases.atom'));
});
