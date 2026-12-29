<?php

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Support\SupportBundle\WorkspaceReport;
use Illuminate\Support\Str;

function reportJob(Machine $machine, array $with = []): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'deploy',
        'service' => 'shop',
        'state' => 'failed',
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'env' => ['GREETING' => 'velvet-otter-moon']]],
        'log' => ['Building the image', 'npm ERR! missing script: build'],
        'error' => ['phase' => 'build', 'message' => 'The build failed'],
        ...$with,
    ]);
}

function reportMonitor(Workspace $workspace, string $name): Monitor
{
    return $workspace->monitors()->create(['name' => $name, 'type' => 'http', 'url' => 'https://example.com', 'interval_seconds' => 60, 'timeout_seconds' => 10]);
}

test('any member can download the report, and nobody else', function () {
    $workspace = Workspace::factory()->create();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $url = $workspace->url().'/settings/support-report';

    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();

    $response = $this->actingAs($viewer)->get($url)->assertOk()->assertSee('Your role:  viewer');
    expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="serveros-report-[\d-]+\.txt"$/')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('it lists the machines, what failed lately with its last lines, and monitors that are down', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-01']);
    $machine->forceFill([
        'uid' => 'uid-web-01',
        'last_seen_at' => now(),
        'daemon_version' => 'v0.1.1-pre.68',
        'facts' => ['os' => 'ubuntu', 'os_version' => '24.04', 'arch' => 'x86_64'],
        'inventory' => ['services' => [
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'status' => 'running'],
            ['key' => 'systemd:redis.service', 'name' => 'redis', 'status' => 'stopped'],
        ]],
    ])->save();
    reportJob($machine);
    reportJob($machine, ['service' => 'old-app', 'created_at' => now()->subDays(20)]);
    reportJob($machine, ['service' => 'fine-app', 'state' => 'succeeded']);
    $down = reportMonitor($workspace, 'Shop checkout');
    $down->incidents()->create(['started_at' => now()->subHour(), 'cause' => 'HTTP 502']);
    reportMonitor($workspace, 'Blog');

    $text = (new WorkspaceReport($workspace))->text($workspace->owner);

    expect($text)
        ->toContain('web-01: online')
        ->toContain('ubuntu 24.04, x86_64')
        ->toContain('v0.1.1-pre.68')
        ->toContain('Services:  2, not running: redis (stopped)')
        ->toContain('deploy of shop on web-01')
        ->toContain('failed at build: The build failed')
        ->toContain('npm ERR! missing script: build')
        ->toContain('Shop checkout, since')
        ->toContain('HTTP 502')
        ->not->toContain('old-app')
        ->not->toContain('fine-app')
        ->not->toContain('Blog');
});

test('secrets, addresses and console output stay out', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-01', 'ip_address' => '203.0.113.7']);
    reportJob($machine, ['log' => [
        'Using greeting velvet-otter-moon',
        'DB_PASSWORD=hunter2hunter2',
        'connecting to postgres://app:s3cretpw@db.internal:5432/app',
        '-----BEGIN PRIVATE KEY-----',
        'MIIEvAIBADANBgkqhkiG9w0BAQEFAASC',
        '-----END PRIVATE KEY-----',
        'dial tcp 198.51.100.24:443: refused',
        'dial tcp [2001:db8::42]:443: refused',
        'listening on 127.0.0.1:3000 at 10:12:33',
        'mail to someone@example.com bounced',
    ]]);
    reportJob($machine, ['kind' => 'service_exec', 'service' => 'console-thing', 'log' => ['typed this by hand']]);

    $text = (new WorkspaceReport($workspace))->text($workspace->owner);

    expect((new WorkspaceReport($workspace))->text($workspace->owner, 'Chrome/143.0.0.0'))->toContain('Browser:    Chrome/143.0.0.0')
        ->and($text)
        ->toContain('Using greeting [redacted]')
        ->toContain('dial tcp [ip]:443: refused')
        ->toContain('dial tcp [[ip]]:443: refused')
        ->toContain('listening on 127.0.0.1:3000 at 10:12:33')
        ->toContain('mail to [email] bounced');
    foreach (['velvet-otter-moon', 'hunter2', 's3cretpw', 'MIIEvAIBADANBgkqhkiG9w0BAQEFAASC', '203.0.113.7', '198.51.100.24', '2001:db8', 'someone@example.com', 'console-thing', 'typed this by hand'] as $secret) {
        expect($text)->not->toContain($secret);
    }
});

test('another workspace’s machines and failures never show', function () {
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    reportJob(Machine::factory()->for($other)->create(['name' => 'their-box']), ['service' => 'their-app']);

    expect((new WorkspaceReport($workspace))->text($workspace->owner))
        ->toContain('None connected.')
        ->not->toContain('their-box')
        ->not->toContain('their-app');
});
