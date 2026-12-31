<?php

use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// serveros-panel share-ports and the updater that runs it, against stand-ins
// for the programs they use. What a stand-in is asked to do goes in "calls".
// Linux only: the script uses GNU sed.

beforeEach(function () {
    $this->install = sys_get_temp_dir().'/serveros-share-'.bin2hex(random_bytes(5));
    foreach (['bin', 'caddy', 'data', 'systemd'] as $dir) {
        File::makeDirectory("{$this->install}/{$dir}", recursive: true);
    }
    File::put("{$this->install}/compose.yaml", "name: serveros\n");
    File::put("{$this->install}/daemon.toml", "[panel]\nid = \"not-this\"\n\n[machine]\nid = \"2653656d-5f22-45e2-b3bb-23b37b7164bd\"\n");
    File::put("{$this->install}/.env", $this->env = "SERVEROS_IMAGE=serveros/panel:2026.12.31\nSERVEROS_DOMAIN=panel.example.com\nACME_EMAIL=ops@example.com\n");
    File::put("{$this->install}/calls", '');
    File::put("{$this->install}/serveros-panel", str_replace(
        ['/etc/cron.d/serveros-panel', '/etc/caddy', '/var/lib/caddy', '/etc/serveros/daemon.toml', '/run/systemd/system'],
        ["{$this->install}/cron", "{$this->install}/caddy", "{$this->install}/data", "{$this->install}/daemon.toml", "{$this->install}/systemd"],
        File::get(base_path('docker/self-hosted/serveros-panel')),
    ));
    chmod("{$this->install}/serveros-panel", 0755);

    $fakes = [
        'docker' => <<<'SH'
            case "$*" in
                *'panel:update-claim '*) echo "$FAKE_CLAIM" ;;
                *'panel:backup-schedule'*|*' tar cf - '*) exit 1 ;;
            esac
            SH,
        'systemctl' => '[ "$1" != is-active ] || [ -z "$FAKE_CADDY_DOWN" ]',
        'ss' => 'for port in $FAKE_TAKEN; do echo "LISTEN 0 4096 127.0.0.1:$port 0.0.0.0:*"; done',
        'ufw' => '[ "$1" != status ] || echo "Status: active"',
        'id' => 'echo 0',
        'ip' => 'echo "1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.10 uid 0"',
        ...array_fill_keys(['caddy', 'curl', 'chown', 'dpkg-query', 'firewall-cmd', 'sleep'], ':'),
    ];
    foreach ($fakes as $name => $body) {
        File::put("{$this->install}/bin/{$name}", "#!/usr/bin/env bash\necho \"{$name} \$*\" >> \"\$SERVEROS_DIR/calls\"\n{$body}\n");
        chmod("{$this->install}/bin/{$name}", 0755);
    }
});

afterEach(fn () => File::deleteDirectory($this->install));

/**
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 */
function panelScript(array $command, array $env = []): ProcessResult
{
    $install = test()->install;

    return Process::env([
        'PATH' => "{$install}/bin:".getenv('PATH'), 'SERVEROS_DIR' => $install, 'SERVEROS_IMAGE' => false,
        'FAKE_CLAIM' => '', 'FAKE_CADDY_DOWN' => '', 'FAKE_TAKEN' => '', ...$env,
    ])->run(['bash', "{$install}/serveros-panel", ...$command]);
}

test('sharing puts Caddy in front of the panel, on ports nothing else uses, and off takes it away again', function () {
    $result = panelScript(['share-ports'], ['FAKE_TAKEN' => '18080 18081 47120']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_FRONT=caddy', 'HTTP_PORT=127.0.0.1:18082', 'HTTPS_PORT=127.0.0.1:18443')
        ->and(File::get("{$this->install}/caddy/Caddyfile"))->toContain('email ops@example.com', 'ask http://127.0.0.1:47121/', "import {$this->install}/caddy/serveros.d/*.caddy")
        ->and(File::get("{$this->install}/caddy/serveros-panel.caddy"))->toContain('panel.example.com {', 'reverse_proxy 127.0.0.1:18082', 'http://127.0.0.1:47121 {')
        ->and(File::get("{$this->install}/calls"))->toContain('ufw allow 80/tcp', 'ufw allow 443/tcp', 'systemctl enable caddy')
        ->and(File::exists("{$this->install}/.sharing"))->toBeFalse()
        ->and(panelScript(['share-ports'])->output())->toContain('shares ports 80 and 443 already')
        ->and(panelScript(['bind', '203.0.113.10'])->errorOutput())->toContain('share-ports off first');

    $off = panelScript(['share-ports', 'off']);
    expect($off->successful())->toBeTrue($off->errorOutput())
        ->and(File::get("{$this->install}/.env"))->toBe($this->env)
        ->and(File::exists("{$this->install}/caddy/serveros-panel.caddy"))->toBeFalse()
        ->and(File::get("{$this->install}/calls"))->toContain('systemctl disable --now caddy');
})->onlyOnLinux();

test('when Caddy doesn’t start, the panel goes back to how it was', function () {
    $result = panelScript(['share-ports'], ['FAKE_CADDY_DOWN' => '1']);

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('Caddy didn\'t start', 'The panel is back as it was.')
        ->and(File::get("{$this->install}/.env"))->toBe($this->env)
        ->and(File::exists("{$this->install}/.sharing"))->toBeFalse()
        ->and(File::exists("{$this->install}/caddy/serveros-panel.caddy"))->toBeFalse();
})->onlyOnLinux();

test('an install set up another way, or a Caddy with sites of its own, is left alone', function (string $env, string $caddyfile, string $why) {
    File::append("{$this->install}/.env", $env);
    File::put("{$this->install}/caddy/Caddyfile", $caddyfile);
    $result = panelScript(['share-ports']);

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain($why)
        ->and(File::get("{$this->install}/.env"))->toBe($this->env.$env)
        ->and(File::get("{$this->install}/caddy/Caddyfile"))->toBe($caddyfile);
})->with([
    'a tunnel' => ["SERVEROS_TUNNEL=cloudflare\n", '', 'behind a Cloudflare Tunnel'],
    'one address' => ["SERVEROS_BIND=203.0.113.10\n", '', 'bound to 203.0.113.10'],
    'ports of its own' => ["HTTPS_PORT=8444\n", '', 'web settings of its own'],
    'somebody’s Caddyfile' => ['', "shop.example.com {\n\trespond hi\n}\n", 'has sites of its own'],
])->onlyOnLinux();

test('the updater says which machine this is and whether it can share, shares when asked, and says how it went', function (string $down, string $said) {
    $result = panelScript(['updater'], ['FAKE_CLAIM' => 'share', 'FAKE_CADDY_DOWN' => $down]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->install}/calls"))->toContain('panel:update-claim --machine=2653656d-5f22-45e2-b3bb-23b37b7164bd --share=ok', $said);
})->with([
    'it worked' => ['', "panel:share-finished\n"],
    'it didn’t' => ['1', "panel:share-finished --failed=Caddy didn't start (journalctl -u caddy says why). The panel is back as it was."],
])->onlyOnLinux();

test('sharing that was cut off partway is put back by the next run of the updater', function () {
    File::put("{$this->install}/.sharing", '');
    File::append("{$this->install}/.env", "SERVEROS_FRONT=caddy\nHTTP_PORT=127.0.0.1:18080\nHTTPS_PORT=127.0.0.1:18443\n");
    $result = panelScript(['updater'], ['FAKE_CLAIM' => 'share']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->install}/.env"))->toBe($this->env)
        ->and(File::exists("{$this->install}/.sharing"))->toBeFalse()
        ->and(File::get("{$this->install}/calls"))->toContain('panel:share-finished --failed=The server restarted partway')->not->toContain('update-claim');
})->onlyOnLinux();
