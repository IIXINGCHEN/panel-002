<?php

use Symfony\Component\Yaml\Yaml;

function selfHostedFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the gateway can’t read Caddy’s data, where its private keys are', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(collect($compose['services']['gateway']['volumes'])->filter(fn (string $volume) => str_starts_with($volume, 'caddy-data:')))->toBeEmpty()
        ->and(selfHostedFile('docs/self-hosting.md'))->not->toContain('GATEWAY_PANEL_CA=/data/');
});

test('Redis asks for the password the install sets, and the panel sends it', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(implode(' ', $compose['services']['redis']['command']))->toContain('--requirepass')
        ->and($compose['x-panel']['environment'])->toHaveKey('REDIS_PASSWORD')
        ->and(selfHostedFile('docker/self-hosted/install.sh'))->toContain('REDIS_PASSWORD=%s')
        ->and(selfHostedFile('docker/self-hosted/serveros-panel'))->toContain('set_env REDIS_PASSWORD');
});

test('the scheduler runs under an init, which collects its finished background tasks', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect($compose['services']['scheduler'])->toHaveKey('init', true)
        ->and(Yaml::parse(selfHostedFile('docker/dev/compose.yaml'))['services']['scheduler'])->toHaveKey('init', true);
});

test('the scheduler brings its own init when the compose file has none', function () {
    // php and tini are stand-ins that say how they were called, so nothing here starts a scheduler.
    $bin = sys_get_temp_dir().'/serveros-entrypoint-'.bin2hex(random_bytes(6));
    mkdir($bin);
    foreach (['php', 'tini'] as $command) {
        file_put_contents("{$bin}/{$command}", "#!/bin/sh\necho {$command} \"\$@\"\n");
        chmod("{$bin}/{$command}", 0755);
    }
    preg_match('/^    scheduler\)\n.*?^        ;;$/ms', selfHostedFile('docker/self-hosted/entrypoint.sh'), $role);
    $run = fn (string $pid): string => trim((string) shell_exec("PATH={$bin} /bin/sh -c ".escapeshellarg(
        'prepare_storage() { :; }; wait_for_database() { :; }; optimize() { :; }; case scheduler in '.str_replace('"$$"', $pid, $role[0]).' esac'
    )));

    try {
        expect($run('1'))->toBe('tini -- php artisan schedule:work --no-interaction')
            ->and($run('7'))->toBe('php artisan schedule:work --no-interaction')
            ->and(selfHostedFile('docker/self-hosted/Dockerfile'))->toMatch('/apt-get install [^\n]* tini /');
    } finally {
        array_map(unlink(...), ["{$bin}/php", "{$bin}/tini"]);
        rmdir($bin);
    }
});

test('the gateway is built from the daemon commit the panel is tested with', function () {
    expect(selfHostedFile('docker/self-hosted/Dockerfile'))->toMatch('/ARG DAEMON_COMMIT=[0-9a-f]{40}\n/')
        ->toContain('rev-parse HEAD)" = "${DAEMON_COMMIT}"');
});

test('the plain-server steps keep the code out of the web server user’s hands', function () {
    $docs = selfHostedFile('docs/self-hosting.md');

    expect($docs)->not->toContain("build it, as the web server's user")
        ->not->toContain("then as the web server's user in the panel's folder")
        ->toContain('chown -R www-data:www-data storage bootstrap/cache .env')
        ->toContain('composer install --no-dev --optimize-autoloader --no-scripts')
        ->toContain('sudo -u www-data php artisan package:discover');
});

test('a self-hosted panel needs one DNS record, and nothing asks for a wildcard', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');

    expect($script)->not->toContain('*.$DOMAIN')
        ->not->toContain('*.panel.example.com')
        ->not->toContain('serveros-check-')
        ->and(selfHostedFile('README.md'))->not->toContain('*.panel.example.com')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain("there's no wildcard record to add");
});

test('without a domain the installer uses a name made from the server’s address', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');
    preg_match_all('/^(?:is_ipv4|ip_domain)\(\) .*$/m', $script, $functions);
    expect($functions[0])->toHaveCount(2);

    $run = fn (string $call): string => trim((string) shell_exec('bash -c '.escapeshellarg(implode("\n", $functions[0])."\n".$call)));

    expect($run('ip_domain 203.0.113.10'))->toBe('203-0-113-10.sslip.io')
        ->and($run('ip_domain 2a01:4f8:c17:b8f::2'))->toBe('2a01-4f8-c17-b8f--2.sslip.io')
        ->and($run('is_ipv4 203.0.113.10 && echo yes'))->toBe('yes')
        ->and($run('is_ipv4 panel.example.com || echo no'))->toBe('no')
        ->and($script)->toContain('[ "$IP_DOMAIN" = 1 ] && [ -z "$EMAIL" ]')
        ->toContain('serveros-panel domain panel.example.com');
});

test('the docs only run commands in containers the compose file defines', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));
    preg_match_all('/docker compose exec ([a-z0-9-]+)/', selfHostedFile('docs/self-hosting.md'), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_unique(array_diff($matches[1], array_keys($compose['services'])))))->toBeEmpty();
});

test('the panel command moves an install to another domain', function () {
    $panel = selfHostedFile('docker/self-hosted/serveros-panel');

    expect($panel)->toContain('domain) domain "$@" ;;')
        ->toContain('set_env SERVEROS_DOMAIN "$name"')
        ->toContain('serveros-panel domain <name> [email]')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain('serveros-panel domain panel.example.com you@example.com');
});

/** The installer's shell functions by name, to run on their own. */
function installerFunctions(string ...$names): string
{
    $script = selfHostedFile('docker/self-hosted/install.sh');

    return implode("\n", array_map(function (string $name) use ($script): string {
        preg_match('/^'.preg_quote($name, '/').'\(\) \{.*?^\}$|^'.preg_quote($name, '/').'\(\) \{.*\}$/ms', $script, $match);

        return $match[0] ?? throw new RuntimeException("No {$name}() in install.sh");
    }, $names));
}

test('with --bind the panel and the gateway listen on that one address, and every address without it', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));
    $script = selfHostedFile('docker/self-hosted/install.sh');

    expect($compose['services']['gateway']['ports'])->toBe(['${GATEWAY_PUBLISH:-${GATEWAY_PORT:-8443}}:8443'])
        ->and($compose['services']['web']['ports'])->toBe(['${HTTP_PORT:-80}:80', '${HTTPS_PORT:-443}:443', '${HTTPS_PORT:-443}:443/udp'])
        ->and($compose['x-panel']['environment']['DAEMON_GATEWAY_HOST'])->toBe('${SERVEROS_GATEWAY_HOST:-${SERVEROS_DOMAIN}}:${GATEWAY_PORT:-8443}')
        ->and($script)->toContain('--bind=*) BIND="${arg#--bind=}" ;;')
        ->toContain('set_env SERVEROS_BIND "$BIND"')
        ->toContain('set_env HTTP_PORT "$on:$(port_number "$http" 80)"')
        ->toContain('set_env GATEWAY_PUBLISH "$on:$(port_number "$gateway" 8443)"')
        ->toContain('BIND="${BIND:-$(existing SERVEROS_BIND)}"')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain('--bind=203.0.113.10');
});

test('with --bind only a program on that address, or on all of them, has a port the panel needs', function () {
    $run = fn (string $call): string => trim((string) shell_exec('bash -c '.escapeshellarg(installerFunctions('only_on', 'port_number')."\n".$call)));
    $listening = implode('\n', [
        'LISTEN 0 511 198.51.100.7:80 0.0.0.0:* users:(("nginx",pid=10,fd=6))',
        'LISTEN 0 511 203.0.113.10:443 0.0.0.0:* users:(("apache2",pid=11,fd=4))',
        'LISTEN 0 511 [::]:8443 [::]:* users:(("haproxy",pid=12,fd=5))',
        'LISTEN 0 511 [2001:db8::10]:80 [::]:* users:(("caddy",pid=13,fd=7))',
    ]);
    $owners = fn (string $address): string => $run("printf '{$listening}\\n' | only_on 4 '{$address}' | sed -n 's/.*((\"\\([a-z0-9]*\\)\".*/\\1/p' | tr '\\n' ' '");

    expect($owners('203.0.113.10'))->toBe('apache2 haproxy')
        ->and($owners('198.51.100.7'))->toBe('nginx haproxy')
        ->and($owners('2001:DB8::10'))->toBe('haproxy caddy')
        ->and($owners(''))->toBe('nginx apache2 haproxy caddy')
        ->and($run('port_number 203.0.113.10:8080 80'))->toBe('8080')
        ->and($run('port_number "[2001:db8::10]:443" 443'))->toBe('443')
        ->and($run('port_number "" 8443'))->toBe('8443');
});

test('--bind takes one of the server’s addresses, and refuses anything else', function (string $bind, string $error) {
    $script = dirname(__DIR__, 2).'/docker/self-hosted/install.sh';
    $output = (string) shell_exec('bash '.escapeshellarg($script).' --check '.escapeshellarg("--bind={$bind}").' 2>&1; echo "exit=$?"');

    expect($output)->toContain($error)->toContain('exit=1');
})->with([
    'not an address' => ['panel.example.com', 'isn\'t an IP address'],
    'every address' => ['0.0.0.0', 'Leave it out to listen on all of them'],
    'every IPv6 address' => ['[::]', 'Leave it out to listen on all of them'],
]);
