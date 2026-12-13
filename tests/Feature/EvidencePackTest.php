<?php

use App\Enums\Feature;
use App\Enums\Limit;
use App\Enums\Plan;
use App\Models\AccessReview;
use App\Models\Activity;
use App\Models\Machine;
use App\Models\MachineVulnerability;
use App\Models\User;
use App\Models\Vulnerability;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use Inertia\Testing\AssertableInertia as Assert;

test('evidence packs come with every plan, and not with self-hosted unless licensed', function () {
    foreach (Plan::cases() as $plan) {
        expect(Workspace::factory()->onPlan($plan)->create()->hasFeature(Feature::EvidencePacks))->toBeTrue();
    }
    expect(Workspace::factory()->trialExpired()->create()->hasFeature(Feature::EvidencePacks))->toBeFalse()
        ->and(in_array(Feature::EvidencePacks, SelfHostedEntitlements::FREE_FEATURES, true))->toBeFalse();
});

test('the Evidence page sums up the period for owners and admins', function () {
    $this->withoutVite();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    Activity::system($workspace->id, 'machine.cves_fixed', null, $machine, ['count' => 2, 'cves' => [
        ['cve' => 'CVE-2026-1', 'severity' => 'critical', 'found' => now()->subDays(20)->toIso8601String(), 'days' => 3.0],
        ['cve' => 'CVE-2026-2', 'severity' => 'critical', 'found' => now()->subDays(40)->toIso8601String(), 'days' => 30.0],
    ]]);
    $open = Vulnerability::query()->create(['cve' => 'CVE-2026-3', 'severity' => 'high']);
    MachineVulnerability::query()->create(['machine_id' => $machine->id, 'vulnerability_id' => $open->id, 'source' => 'curl', 'packages' => ['curl'], 'detected_at' => now()->subDays(45)]);
    Activity::system($workspace->id, 'service.deploy_done', 'Shop', $machine);
    Activity::system($workspace->id, 'service.deploy_failed', 'Shop', $machine);

    $this->actingAs($workspace->owner)->get($workspace->url('/evidence'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Evidence')
            ->where('available', true)
            ->where('period', 'quarter')
            ->where('framework', 'soc2')
            ->where('summary.patches.fixed', 2)
            ->where('summary.patches.open', 1)
            ->where('summary.patches.overdue', 1)
            ->where('summary.patches.severities.0.severity', 'critical')
            ->where('summary.patches.severities.0.onTarget', 50)
            ->where('summary.changes.deploys', 1)
            ->where('summary.changes.deploysFailed', 1)
            ->where('summary.access.members', 1)
            ->where('access.0.kind', 'member')
            ->where('controls.0.id', 'CC6.1'));

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->get($workspace->url('/evidence'))->assertForbidden();
});

test('without evidence packs the page says so and the pack can’t be downloaded', function () {
    $this->withoutVite();
    $inner = app(Entitlements::class);
    app()->instance(Entitlements::class, new class($inner) implements Entitlements
    {
        public function __construct(private readonly Entitlements $inner) {}

        public function active(Workspace $workspace): bool
        {
            return $this->inner->active($workspace);
        }

        public function has(Workspace $workspace, Feature $feature): bool
        {
            return $feature !== Feature::EvidencePacks && $this->inner->has($workspace, $feature);
        }

        public function limit(Workspace $workspace, Limit $limit): ?int
        {
            return $this->inner->limit($workspace, $limit);
        }
    });
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();

    $this->actingAs($workspace->owner)->get($workspace->url('/evidence'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('available', false)->where('summary', null));
    $this->get($workspace->url('/evidence/download'))->assertForbidden();
});

test('the pack is a ZIP of the summary and its rows, with a hash for every file', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    Activity::system($workspace->id, 'service.deploy_done', 'Shop', $machine, ['seconds' => 40]);
    Activity::system($workspace->id, 'machine.cves_fixed', null, $machine, ['count' => 1, 'cves' => [
        ['cve' => 'CVE-2026-9', 'severity' => 'high', 'found' => now()->subDays(4)->toIso8601String(), 'days' => 4.0],
    ]]);

    $response = $this->actingAs($workspace->owner)->get($workspace->url('/evidence/download?period=year&framework=iso27001'));
    $response->assertOk()->assertDownload();

    $zip = new ZipArchive;
    expect($zip->open($response->getFile()->getPathname()))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    expect($names)->toContain('summary.html', 'patches.csv', 'access.csv', 'changes.csv', 'deploys.csv', 'backups.csv', 'sign-ins.csv', 'manifest.json');

    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    expect($manifest['framework'])->toBe('ISO 27001');
    foreach ($manifest['files'] as $file) {
        expect(hash('sha256', (string) $zip->getFromName($file['file'])))->toBe($file['sha256']);
    }
    expect((string) $zip->getFromName('patches.csv'))->toContain('web-1,CVE-2026-9,high')
        ->and((string) $zip->getFromName('summary.html'))->toContain('A.8.8')->toContain('Acme')
        ->and((string) $zip->getFromName('deploys.csv'))->toContain('service.deploy_done');
    $zip->close();

    expect(Activity::query()->where('action', 'evidence.export')->sole()->meta['framework'])->toBe('ISO 27001');
});

test('an access review takes the list from the workspace, and keeps each decision', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $sam = User::factory()->create(['name' => 'Sam']);
    $workspace->members()->attach($sam, ['role' => 'admin']);

    $this->actingAs($workspace->owner)->post($workspace->url('/evidence/reviews'), [
        'decisions' => [
            "member:{$sam->id}" => ['decision' => 'remove', 'note' => 'Left the team'],
            'member:999999' => ['decision' => 'remove'],
        ],
        'note' => 'Q4 review',
    ])->assertRedirect();

    $review = AccessReview::query()->sole();
    expect($review->items)->toHaveCount(2)
        ->and($review->removed)->toBe(1)
        ->and($review->kept)->toBe(1)
        ->and($review->note)->toBe('Q4 review')
        ->and(collect($review->items)->firstWhere('key', "member:{$sam->id}"))->toMatchArray(['decision' => 'remove', 'note' => 'Left the team']);
    expect(Activity::query()->where('action', 'access_review.done')->sole()->meta)->toMatchArray(['kept' => 1, 'removed' => 1]);
});
