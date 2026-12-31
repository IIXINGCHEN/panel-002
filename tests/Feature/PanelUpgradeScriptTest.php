<?php

use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// serveros-panel upgrade, run against a stand-in for docker. Its own variables
// say which images can be pulled (FAKE_DOCKER_REGISTRY), which are on the
// server (FAKE_DOCKER_LOCAL) and which one the web container runs. Linux only:
// the script uses GNU sed.

beforeEach(function () {
    $this->install = sys_get_temp_dir().'/serveros-upgrade-'.bin2hex(random_bytes(5));
    File::makeDirectory("{$this->install}/bin", recursive: true);
    File::put("{$this->install}/compose.yaml", "name: serveros\n");
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=serveros/panel:3.11.0\nDB_PASSWORD=fake-password\n");

    // Its own copy of the script, kept away from /usr/local/bin and /etc/cron.d.
    File::put("{$this->install}/serveros-panel", str_replace(
        ['/usr/local/bin/serveros-panel', '/etc/cron.d/serveros-panel'],
        ["{$this->install}/installed", "{$this->install}/cron"],
        File::get(base_path('docker/self-hosted/serveros-panel')),
    ));

    // An image's ID is "id-of-" and its name.
    File::put("{$this->install}/bin/docker", <<<'SH'
    #!/usr/bin/env bash
    has() { case " $1 " in *" $2 "*) return 0 ;; *) return 1 ;; esac; }
    case "$1" in
        pull)
            [ -z "$FAKE_DOCKER_RETRY_STATUS" ] || exit "$FAKE_DOCKER_RETRY_STATUS"
            has "$FAKE_DOCKER_REGISTRY" "${@: -1}" ;;
        image) has "$FAKE_DOCKER_LOCAL" "${@: -1}" && echo "id-of-${@: -1}" ;;
        run)
            [ "${@: -1}" != "/app/docker/self-hosted/$FAKE_DOCKER_UNREADABLE" ] || exit 1
            echo extracted ;;
        inspect) echo "id-of-$FAKE_DOCKER_RUNNING" ;;
        compose)
            shift 3
            case "$*" in
                'exec -T web php artisan panel:update-claim '*) echo '17 2026.12.15.1' ;;
                'exec -T web php artisan panel:update-finished 17') echo finished ;;
                'exec -T web php artisan panel:update-finished 17 --failed='*) echo "$*" ;;
                'exec -T web cat /app/VERSION') echo "${FAKE_DOCKER_VERSION:-2026.12.15.1}" ;;
                'exec -T db '*) echo "$*" ;;
                'ps -q web') echo web ;;
                pull)
                    [ -z "$FAKE_DOCKER_PULL_STATUS" ] || exit "$FAKE_DOCKER_PULL_STATUS"
                    has "$FAKE_DOCKER_REGISTRY" "${SERVEROS_IMAGE:-$(sed -n 's/^SERVEROS_IMAGE=//p' .env)}" ;;
            esac ;;
    esac
    SH);
    chmod("{$this->install}/bin/docker", 0755);
});

afterEach(fn () => File::deleteDirectory($this->install));

function upgradeTo(string $version, string $registry = '', string $local = '', string $running = 'serveros/panel:3.11.0', string $pullStatus = '', string $retryStatus = '', string $unreadable = ''): ProcessResult
{
    $install = test()->install;

    return Process::env([
        'PATH' => "{$install}/bin:".getenv('PATH'),
        'SERVEROS_DIR' => $install,
        'SERVEROS_IMAGE' => false,
        'FAKE_DOCKER_REGISTRY' => $registry,
        'FAKE_DOCKER_LOCAL' => $local,
        'FAKE_DOCKER_RUNNING' => $running,
        'FAKE_DOCKER_PULL_STATUS' => $pullStatus,
        'FAKE_DOCKER_RETRY_STATUS' => $retryStatus,
        'FAKE_DOCKER_UNREADABLE' => $unreadable,
    ])->run(['bash', "{$install}/serveros-panel", 'upgrade', $version]);
}

test('an upgrade pulls the new image and names it in .env', function () {
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->not->toContain('already here')
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_IMAGE=serveros/panel:3.12.0');
})->onlyOnLinux();

test('an upgrade keeps the registry port on an untagged image', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=registry.example:5000/team/panel\n");
    $result = upgradeTo('2026.12.15.1', registry: 'registry.example:5000/team/panel:2026.12.15.1');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->install}/.env"))->toBe("SERVEROS_IMAGE=registry.example:5000/team/panel:2026.12.15.1\n");
})->onlyOnLinux();

test('an upgrade to an image built on the server uses the one already here', function () {
    $result = upgradeTo('3.12.0', local: 'serveros/panel:3.12.0');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('couldn\'t pull serveros/panel:3.12.0: using the one already here.')
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_IMAGE=serveros/panel:3.12.0');
})->onlyOnLinux();

test('an upgrade to an image that is nowhere stops and leaves .env as it was', function () {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', local: 'serveros/panel:3.11.0');

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('there\'s no image by that name here')
        ->and(File::get("{$this->install}/.env"))->toBe($env);
})->onlyOnLinux();

test('a panel that shares its ports isn’t moved to a version that can’t', function () {
    $env = File::get("{$this->install}/.env")."SERVEROS_FRONT=caddy\n";
    File::put("{$this->install}/.env", $env);
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0');

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('Run serveros-panel share-ports off first')
        ->and(File::get("{$this->install}/.env"))->toBe($env)
        ->and(File::exists("{$this->install}/compose.yaml.new"))->toBeFalse();
})->onlyOnLinux();

test('an upgrade stops when it can’t pull and the copy here is the one running', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=ghcr.io/serveroshq/panel:latest\n");
    $latest = 'ghcr.io/serveroshq/panel:latest';
    $result = upgradeTo('', local: $latest, running: $latest);

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('the one here is already running')
        ->and($result->output())->not->toContain('Upgraded');
})->onlyOnLinux();

test('an image rebuilt under the running tag is used', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=serveros/panel:latest\n");
    $result = upgradeTo('', local: 'serveros/panel:latest', running: 'the-build-before');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('using the one already here.');
})->onlyOnLinux();

test('an upgrade stops when an image other than the panel’s can’t be pulled', function () {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0', pullStatus: '1');

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('couldn\'t pull every image')
        ->and(File::get("{$this->install}/.env"))->toBe($env);
})->onlyOnLinux();

test('a pull stopped with Ctrl-C stops the upgrade', function (string $pullStatus, string $retryStatus) {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', local: 'serveros/panel:3.12.0', pullStatus: $pullStatus, retryStatus: $retryStatus);

    expect($result->exitCode())->toBe(130)
        ->and($result->output())->not->toContain('already here')
        ->and(File::get("{$this->install}/.env"))->toBe($env);
})->with([
    'the first pull' => ['130', ''],
    'the second look at the panel’s image' => ['1', '130'],
])->onlyOnLinux();

test('a quoted image in .env is read without the quotes', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=\"serveros/panel:3.11.0\"\n");
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0');

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(File::get("{$this->install}/.env"))->toBe("SERVEROS_IMAGE=serveros/panel:3.12.0\n");
})->onlyOnLinux();

test('the updater pins the claimed version even when the install tracks latest', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=serveros/panel:latest\n");
    chmod("{$this->install}/serveros-panel", 0755);
    $result = Process::env([
        'PATH' => "{$this->install}/bin:".getenv('PATH'),
        'SERVEROS_DIR' => $this->install,
        'SERVEROS_IMAGE' => false,
        'FAKE_DOCKER_REGISTRY' => 'serveros/panel:2026.12.15.1',
    ])->run(['bash', "{$this->install}/serveros-panel", 'updater']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('Backing up first', 'Pulling serveros/panel:2026.12.15.1', 'finished')
        ->and(File::get("{$this->install}/.env"))->toContain('SERVEROS_IMAGE=serveros/panel:2026.12.15.1');
})->onlyOnLinux();

test('an unreadable release file leaves the installed files and image pin alone', function (string $file) {
    $env = File::get("{$this->install}/.env");
    $result = upgradeTo('3.12.0', registry: 'serveros/panel:3.12.0', unreadable: $file);

    expect($result->failed())->toBeTrue()
        ->and($result->errorOutput())->toContain('from serveros/panel:3.12.0', '.env still names serveros/panel:3.11.0')
        ->and(File::get("{$this->install}/.env"))->toBe($env)
        ->and(File::get("{$this->install}/compose.yaml"))->toBe("name: serveros\n")
        ->and(File::exists("{$this->install}/installed"))->toBeFalse();
})->with(['compose.yaml', 'serveros-panel'])->onlyOnLinux();

test('the updater reports a failed rollback when the newer version is still running', function () {
    File::put("{$this->install}/.env", "SERVEROS_IMAGE=serveros/panel:2026.12.16\n");
    chmod("{$this->install}/serveros-panel", 0755);
    $result = Process::env([
        'PATH' => "{$this->install}/bin:".getenv('PATH'),
        'SERVEROS_DIR' => $this->install,
        'SERVEROS_IMAGE' => false,
        'FAKE_DOCKER_REGISTRY' => 'serveros/panel:2026.12.15.1',
        'FAKE_DOCKER_VERSION' => '2026.12.16',
    ])->run(['bash', "{$this->install}/serveros-panel", 'updater']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('panel:update-finished 17 --failed=The panel is running 2026.12.16. Expected 2026.12.15.1.');
})->onlyOnLinux();

test('a restore recreates the database before loading it', function () {
    File::put("{$this->install}/database.dump", 'dump');
    File::put("{$this->install}/storage.tar.gz", 'storage');

    $result = Process::env([
        'PATH' => "{$this->install}/bin:".getenv('PATH'),
        'SERVEROS_DIR' => $this->install,
    ])->run(['bash', "{$this->install}/serveros-panel", 'restore', $this->install]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('DROP DATABASE IF EXISTS serveros -c CREATE DATABASE serveros'.PHP_EOL.'exec -T db pg_restore -U serveros -d serveros --no-owner');
})->onlyOnLinux();
