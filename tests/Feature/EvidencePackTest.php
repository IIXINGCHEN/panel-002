<?php

use App\Enums\Feature;
use App\Enums\Limit;
use App\Enums\Plan;
use App\Models\AccessReview;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\Machine;
use App\Models\MachineVulnerability;
use App\Models\PastBackup;
use App\Models\User;
use App\Models\Vulnerability;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Evidence\EvidencePack;
use Illuminate\Testing\TestResponse;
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
            ->where('summary.patches.onTarget', 50)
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

/** One file out of a downloaded pack. */
function packFile(TestResponse $response, string $file): string
{
    $zip = new ZipArchive;
    expect($zip->open($response->getFile()->getPathname()))->toBeTrue();
    $content = (string) $zip->getFromName($file);
    $zip->close();

    return $content;
}

test('a pack can cover the dates of an audit', function () {
    $this->withoutVite();
    $this->travelTo('2026-12-28 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    foreach (['2026-06-30 23:59:59' => 'Before', '2026-07-01 00:00:00' => 'First', '2026-09-30 23:59:59' => 'Last', '2026-10-01 00:00:00' => 'After'] as $at => $app) {
        $this->travelTo($at);
        Activity::system($workspace->id, 'service.deploy_done', $app, $machine);
    }
    // Open when the period ended and fixed after, then one found after it.
    foreach (['CVE-2026-1' => ['2026-09-10', '2026-10-05'], 'CVE-2026-2' => ['2026-10-02', null], 'CVE-2026-3' => ['2026-07-02', '2026-07-05']] as $cve => [$found, $fixed]) {
        MachineVulnerability::query()->create(['machine_id' => $machine->id, 'vulnerability_id' => Vulnerability::query()->create(['cve' => $cve, 'severity' => 'critical'])->id, 'source' => $cve, 'packages' => ['curl'], 'detected_at' => $found, 'resolved_at' => $fixed]);
    }
    $this->travelTo('2026-12-28 12:00:00');

    $dates = '?period=custom&from=2026-07-01&to=2026-09-30';
    $this->actingAs($workspace->owner)->get($workspace->url('/evidence'.$dates))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('period', 'custom')
            ->where('from', '2026-07-01T00:00:00+00:00')
            ->where('to', '2026-09-30T23:59:59+00:00')
            ->where('earliest', '2025-12-28')
            ->where('today', '2026-12-28')
            ->where('summary.changes.deploys', 2)
            ->where('summary.patches.open', 1)
            ->where('summary.patches.overdue', 1));

    $response = $this->get($workspace->url('/evidence/download'.$dates))->assertOk()->assertDownload('evidence-acme-soc2-2026-07-01-to-2026-09-30.zip');
    expect(packFile($response, 'deploys.csv'))->toContain('First')->toContain('Last')->not->toContain('Before')->not->toContain('After')
        ->and(packFile($response, 'open-vulnerabilities.csv'))->toContain('CVE-2026-1')->not->toContain('CVE-2026-2')->not->toContain('CVE-2026-3');
});

test('dates outside the record come back to it, and a custom period needs both', function () {
    $this->withoutVite();
    $this->travelTo('2026-12-28 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();

    $this->actingAs($workspace->owner)->get($workspace->url('/evidence?period=custom&from=2030-01-01&to=2020-01-01'))
        ->assertInertia(fn (Assert $page) => $page->where('from', '2025-12-28T00:00:00+00:00')->where('to', '2026-12-28T12:00:00+00:00'));
    $this->get($workspace->url('/evidence?period=custom&from=2026-07-01'))->assertSessionHasErrors('to');
    $this->get($workspace->url('/evidence?period=custom&from=2026-07-01&to=soon'))->assertSessionHasErrors('to');
});

test('a workspace can set its own fix targets, and packs measure against them', function () {
    $this->withoutVite();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    Activity::system($workspace->id, 'machine.cves_fixed', null, $machine, ['count' => 1, 'cves' => [
        ['cve' => 'CVE-2026-9', 'severity' => 'critical', 'found' => now()->subDays(10)->toIso8601String(), 'days' => 10.0],
    ]]);
    $url = $workspace->url('/evidence/targets');

    $this->actingAs($workspace->owner)->put($url, ['critical' => 7, 'high' => 30, 'medium' => 90, 'low' => 180])->assertSessionHasNoErrors()->assertRedirect();
    expect(Activity::query()->where('action', 'evidence.targets')->sole()->meta)->toEqual(['from' => ['critical' => 14], 'to' => ['critical' => 7]]);

    $this->get($workspace->url('/evidence'))->assertInertia(fn (Assert $page) => $page
        ->where('targets', ['critical' => 7, 'high' => 30, 'medium' => 90, 'low' => 180])
        ->where('summary.patches.severities.0.onTarget', 0));
    $response = $this->get($workspace->url('/evidence/download'));
    expect(packFile($response, 'patches.csv'))->toContain(',10,7,no,')
        ->and(packFile($response, 'summary.html'))->toContain('Critical: 7 days')
        ->and(json_decode(packFile($response, 'manifest.json'), true)['fix_targets_days']['critical'])->toBe(7);

    $this->put($url, ['critical' => 0, 'high' => 400, 'medium' => 'x'])->assertSessionHasErrors(['critical', 'high', 'medium', 'low']);
    $this->put($url, EvidencePack::TARGET_DAYS)->assertSessionHasNoErrors();
    expect($workspace->refresh()->fix_targets)->toBeNull();

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->put($url, EvidencePack::TARGET_DAYS)->assertForbidden();
});

test('backups stay in the pack after their machine is removed, for a year', function () {
    $this->travelTo('2026-12-28 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-db']);
    foreach (['2026-12-01' => 'succeeded', '2026-12-02' => 'failed', '2025-06-01' => 'succeeded'] as $at => $state) {
        $backup = new Backup(['service' => 'docker:db', 'service_name' => 'postgres', 'trigger' => $at === '2026-12-02' ? 'workflow' : 'scheduled', 'state' => $state]);
        $backup->forceFill(['machine_id' => $machine->id, 'created_at' => $at, 'finished_at' => $at, 'bytes' => 1234])->save();
    }
    $before = EvidencePack::lastDays($workspace, 90)->summary()['backups'];
    $machine->delete();

    expect(Backup::query()->count())->toBe(0)
        ->and(PastBackup::query()->count())->toBe(2)
        ->and(EvidencePack::lastDays($workspace, 90)->summary()['backups'])->toMatchArray(['runs' => $before['runs'], 'failed' => $before['failed'], 'covered' => 0, 'machines' => 0]);
    $response = $this->actingAs($workspace->owner)->get($workspace->url('/evidence/download'));
    expect(packFile($response, 'backups.csv'))->toContain('"2026-12-01 00:00:00",old-db,postgres,Backup,Schedule,succeeded')->toContain('Backup,"A workflow",failed');

    $this->travelTo('2027-12-15 12:00:00');
    $this->artisan('model:prune', ['--model' => [PastBackup::class]]);
    expect(PastBackup::query()->count())->toBe(0);
});

test('a machine that moves away leaves its backups in the pack, without counting them twice if it comes back', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create();
    (new Backup(['service' => 'docker:db', 'service_name' => 'postgres', 'trigger' => 'manual', 'state' => 'succeeded']))->forceFill(['machine_id' => $machine->id])->save();
    $runs = fn () => EvidencePack::lastDays($workspace, 90)->summary()['backups']['runs'];

    PastBackup::keep($machine);
    expect($runs())->toBe(1);
    $machine->forceFill(['workspace_id' => $other->id])->save();
    expect($runs())->toBe(1);
});
