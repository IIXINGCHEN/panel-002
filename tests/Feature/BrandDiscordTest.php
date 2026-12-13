<?php

use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('every page knows the Discord to link to, and none when an install leaves it out', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/appearance')
        ->assertInertia(fn (Assert $page) => $page->where('brand.discord', 'https://discord.gg/serveros'));

    config(['serveros.brand.discord_url' => '']);

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/appearance')
        ->assertInertia(fn (Assert $page) => $page->where('brand.discord', null));
});
