<?php

use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('every page knows the roadmap to link to, and none when an install leaves it out', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/appearance')
        ->assertInertia(fn (Assert $page) => $page->where('brand.roadmap', 'https://serveros.com/roadmap'));

    config(['serveros.brand.roadmap_url' => '']);

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/appearance')
        ->assertInertia(fn (Assert $page) => $page->where('brand.roadmap', null));
});
