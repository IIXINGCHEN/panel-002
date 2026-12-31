<?php

use App\Models\OtelDestination;
use App\Models\Tag;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array<string, string> the guide each page's header opens, by page */
function pageGuides(): array
{
    $source = (string) file_get_contents(resource_path('js/lib/guides.ts'));
    preg_match('/pageGuides: Record<string, Guide> = \{(.*?)\n\};/s', $source, $map);
    preg_match_all("/'(workspace[^']+)':\s*'([^']+)'/", $map[1] ?? '', $rows);

    return array_combine($rows[1], $rows[2]);
}

test('every page in the dashboard opens its own guide from the header', function () {
    $pages = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js/pages/workspace'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $pages[] = 'workspace/'.str_replace([resource_path('js/pages/workspace').'/', '.vue'], '', $file->getPathname());
    }

    // These explain themselves, so the button opens the front page of the docs. The last two pick theirs from what's on the page.
    $without = [
        'workspace/settings/Appearance', 'workspace/settings/General', 'workspace/settings/Profile', 'workspace/settings/Theme',
        'workspace/ImportShow', 'workspace/IntegrationShow',
    ];

    expect(array_values(array_diff($pages, array_keys(pageGuides()), $without)))->toBe([])
        ->and(array_values(array_diff(array_keys(pageGuides()), $pages)))->toBe([]);

    foreach (['ImportShow', 'IntegrationShow'] as $page) {
        expect(preg_match('~/guides/moving-from-|integrationGuide\(~', (string) file_get_contents(resource_path("js/pages/workspace/{$page}.vue"))))->toBe(1, $page);
    }
});

test('the guide buttons get the address of the docs on every page, the domains page too', function () {
    $workspace = Workspace::factory()->create();

    foreach (['/machines', '/settings/domains'] as $path) {
        $this->actingAs($workspace->owner)->get($workspace->url($path))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('docsUrl', fn (?string $url): bool => $url !== null && ! str_contains($url, '/guides/')));
    }
});

test('merging a tag moves the telemetry destinations that send from it, and deleting one never widens them', function () {
    $workspace = Workspace::factory()->create();
    [$old, $new] = array_map(fn (string $name): Tag => Tag::query()->forceCreate([
        'workspace_id' => $workspace->id, 'name' => $name, 'key' => $name, 'color' => 'gray',
    ]), ['frontend', 'web']);
    $destination = fn (array $rules): OtelDestination => tap((new OtelDestination)->forceFill([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'name' => 'Mine', 'endpoint' => 'https://otlp.example.com',
        'headers' => [], 'traces' => true, 'metrics' => true, 'logs' => true, 'applies_to' => $rules,
    ]))->save();
    $rule = fn (Tag $tag): array => ['field' => 'tag', 'value' => (string) $tag->id];
    $one = $destination([$rule($old)]);
    $both = $destination([$rule($old), $rule($new)]);
    $everywhere = $destination([]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/tags/{$old->id}/merge", ['into' => $new->id])->assertSessionHasNoErrors();

    expect($one->refresh()->applies_to)->toBe([$rule($new)])
        ->and($both->refresh()->applies_to)->toBe([$rule($new)])
        ->and($everywhere->refresh()->applies_to ?? [])->toBe([]);

    $this->actingAs($workspace->owner)->delete($workspace->url()."/tags/{$new->id}")->assertSessionHasNoErrors();

    expect(Tag::query()->whereKey($new->id)->exists())->toBeFalse()
        ->and($one->refresh()->applies_to)->toBe([$rule($new)]);
});
