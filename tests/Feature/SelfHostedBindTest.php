<?php

use Symfony\Component\Yaml\Yaml;

/** A self-hosted install file, by its path in the repo. */
$file = fn (string $path): string => (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);

/** The named shell functions from the install script, to run on their own. */
$functions = function (string ...$names) use ($file): string {
    $script = $file('docker/self-hosted/install.sh');

    return implode("\n", array_map(function (string $name) use ($script): string {
        preg_match('/^'.preg_quote($name, '/').'\(\) \{.*?^\}$|^'.preg_quote($name, '/').'\(\) \{.*\}$/ms', $script, $match);

        return $match[0] ?? throw new RuntimeException("No {$name}() in install.sh");
    }, $names));
};

/** Runs the installer's --bind settings on an .env, the way the script does, and returns what it holds after. */
$bindSettings = function (string $env, string $bind, bool $tunnel = false, array $ports = []) use ($functions): array {
    $dir = sys_get_temp_dir().'/serveros-bind-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/.env", $env);
    $exports = implode(' ', array_map(fn (string $key, string $value) => "{$key}=".escapeshellarg($value), array_keys($ports), $ports));
    $script = $functions('ipv6_canonical', 'is_ipv6', 'port_number', 'set_env', 'bind_settings')
        ."\ncd ".escapeshellarg($dir)."\n{$exports} BIND=".escapeshellarg($bind).' TUNNEL='.($tunnel ? 1 : 0)
        ."\n! is_ipv6 \"\$BIND\" || BIND=\"\$(ipv6_canonical \"\$BIND\")\"\nbind_settings\n";
    shell_exec('bash -c '.escapeshellarg($script).' 2>&1');
    $lines = array_filter(file("{$dir}/.env", FILE_IGNORE_NEW_LINES));
    shell_exec('rm -rf '.escapeshellarg($dir));

    return collect($lines)->mapWithKeys(fn (string $line) => [strstr($line, '=', true) => substr(strstr($line, '='), 1)])->except('SERVEROS_DOMAIN')->all();
};

test('--bind keeps a new install’s panel and gateway to one address, and running it again moves them', function () use ($bindSettings) {
    $fresh = $bindSettings("SERVEROS_DOMAIN=panel.example.com\n", '203.0.113.10');
    expect($fresh)->toBe([
        'SERVEROS_BIND' => '203.0.113.10',
        'HTTP_PORT' => '203.0.113.10:80',
        'HTTPS_PORT' => '203.0.113.10:443',
        'GATEWAY_PUBLISH' => '203.0.113.10:8443',
    ]);

    $env = "SERVEROS_DOMAIN=panel.example.com\n".collect($fresh)->map(fn (string $value, string $key) => "{$key}={$value}")->implode("\n")."\n";
    expect($bindSettings($env, '203.0.113.11'))->toBe([
        'SERVEROS_BIND' => '203.0.113.11',
        'HTTP_PORT' => '203.0.113.11:80',
        'HTTPS_PORT' => '203.0.113.11:443',
        'GATEWAY_PUBLISH' => '203.0.113.11:8443',
    ]);
});

test('--bind writes an IPv6 address the way the server prints it, in brackets where a port follows', function () use ($bindSettings) {
    expect($bindSettings("SERVEROS_DOMAIN=panel.example.com\n", '2001:0DB8:0:0::10'))->toBe([
        'SERVEROS_BIND' => '2001:db8::10',
        'HTTP_PORT' => '[2001:db8::10]:80',
        'HTTPS_PORT' => '[2001:db8::10]:443',
        'GATEWAY_PUBLISH' => '[2001:db8::10]:8443',
    ]);
});

test('behind a tunnel --bind moves only the gateway, and a custom gateway port stays what machines are told', function () use ($bindSettings) {
    expect($bindSettings("HTTP_PORT=127.0.0.1:18080\nHTTPS_PORT=127.0.0.1:18443\n", '203.0.113.10', tunnel: true))->toBe([
        'HTTP_PORT' => '127.0.0.1:18080',
        'HTTPS_PORT' => '127.0.0.1:18443',
        'SERVEROS_BIND' => '203.0.113.10',
        'GATEWAY_PUBLISH' => '203.0.113.10:8443',
    ])->and($bindSettings("SERVEROS_DOMAIN=panel.example.com\n", '203.0.113.10', ports: ['GATEWAY_PORT' => '9443']))->toBe([
        'SERVEROS_BIND' => '203.0.113.10',
        'HTTP_PORT' => '203.0.113.10:80',
        'HTTPS_PORT' => '203.0.113.10:443',
        'GATEWAY_PORT' => '9443',
        'GATEWAY_PUBLISH' => '203.0.113.10:9443',
    ]);
});

test('a port taken on another address doesn’t stop --bind, whichever way an IPv6 address is written', function () use ($functions) {
    $run = fn (string $call): string => trim((string) shell_exec('bash -c '.escapeshellarg($functions('ipv6_canonical', 'only_on')."\n".$call)));
    $listening = 'LISTEN 0 511 198.51.100.7:80 0.0.0.0:* users:(("nginx",pid=10,fd=6))\nLISTEN 0 511 [2001:db8::10]:443 [::]:* users:(("caddy",pid=13,fd=7))';
    $owners = fn (string $address): string => $run("printf '{$listening}\\n' | only_on 4 \"\$(ipv6_canonical '{$address}')\" | sed -n 's/.*((\"\\([a-z]*\\)\".*/\\1/p' | tr '\\n' ' '");

    expect($owners('2001:0db8::10'))->toBe('caddy')
        ->and($owners('2001:DB8:0:0:0:0:0:10'))->toBe('caddy')
        ->and($owners('2001:db8::11'))->toBe('')
        ->and($run('ipv6_canonical 0:0:0:0:0:0:0:0'))->toBe('::')
        ->and($run('ipv6_canonical fe80:0:0:0:1:0:0:1'))->toBe('fe80::1:0:0:1');
});

test('--bind refuses an image from before it, and a bound gateway is checked where it listens', function () use ($file) {
    $script = $file('docker/self-hosted/install.sh');
    $check = strpos($script, 'grep -q GATEWAY_PUBLISH');
    $compose = Yaml::parse($file('docker/self-hosted/compose.yaml'));

    expect($check)->toBeInt()
        ->and(strpos($script, "    bind_settings\n"))->toBeGreaterThan($check)
        ->and(strpos($script, "printf '%s\\n' \"\$image_compose\" > compose.yaml"))->toBeGreaterThan($check)
        ->and($compose['services']['gateway']['ports'])->toBe(['${GATEWAY_PUBLISH:-${GATEWAY_PORT:-8443}}:8443'])
        ->and($compose['x-panel']['environment']['DAEMON_GATEWAY_PROBE_HOST'])->toBe('${DAEMON_GATEWAY_PROBE_HOST-${SERVEROS_BIND:-host.docker.internal}}');
});

test('serveros-panel bind moves an install that’s running to one address and back, and puts the old settings back when it can’t start there', function () use ($file) {
    if (PHP_OS_FAMILY !== 'Linux') {
        $this->markTestSkipped('serveros-panel runs on Linux (GNU sed).');
    }
    $dir = sys_get_temp_dir().'/serveros-bind-'.bin2hex(random_bytes(4));
    mkdir("{$dir}/bin", 0755, true);
    copy(dirname(__DIR__, 2).'/docker/self-hosted/compose.yaml', "{$dir}/compose.yaml");
    file_put_contents("{$dir}/bin/docker", "#!/bin/bash\nif [ \"\$1\" = compose ] && [[ \" \$* \" == *' up '* ]] && [ -n \"\${FAIL_UP:-}\" ]; then exit 1; fi\nexit 0\n");
    chmod("{$dir}/bin/docker", 0755);
    $panel = dirname(__DIR__, 2).'/docker/self-hosted/serveros-panel';
    $run = fn (string $args, string $env = ''): string => (string) shell_exec("{$env} SERVEROS_DIR=".escapeshellarg($dir).' PATH='.escapeshellarg("{$dir}/bin").':$PATH bash '.escapeshellarg($panel)." {$args} 2>&1");
    $settings = fn (): array => collect(file("{$dir}/.env", FILE_IGNORE_NEW_LINES))->filter()->mapWithKeys(fn (string $line) => [strstr($line, '=', true) => substr(strstr($line, '='), 1)])->except('SERVEROS_DOMAIN')->all();

    file_put_contents("{$dir}/.env", "SERVEROS_DOMAIN=panel.example.com\nHTTP_PORT=8080\n");
    $run('bind 127.0.0.1');
    expect($settings())->toBe(['HTTP_PORT' => '127.0.0.1:8080', 'SERVEROS_BIND' => '127.0.0.1', 'HTTPS_PORT' => '127.0.0.1:443', 'GATEWAY_PUBLISH' => '127.0.0.1:8443']);

    $run('bind all');
    expect($settings())->toBe(['HTTP_PORT' => '8080']);

    expect($run('bind 127.0.0.1', 'FAIL_UP=1'))->toContain("so it's back on its old settings")
        ->and($settings())->toBe(['HTTP_PORT' => '8080'])
        ->and(file_exists("{$dir}/.env.before-bind"))->toBeFalse()
        ->and($run('bind 0.0.0.0'))->toContain('serveros-panel bind all')
        ->and($run('bind panel.example.com'))->toContain("isn't an IP address");

    file_put_contents("{$dir}/.env", "SERVEROS_TUNNEL=cloudflare\nHTTP_PORT=127.0.0.1:18080\nHTTPS_PORT=127.0.0.1:18443\n");
    $run('bind 127.0.0.1');
    expect($settings())->toBe(['SERVEROS_TUNNEL' => 'cloudflare', 'HTTP_PORT' => '127.0.0.1:18080', 'HTTPS_PORT' => '127.0.0.1:18443', 'SERVEROS_BIND' => '127.0.0.1', 'GATEWAY_PUBLISH' => '127.0.0.1:8443'])
        ->and($file('docs/self-hosting.md'))->toContain("sudo serveros-panel upgrade latest\nsudo serveros-panel bind 203.0.113.10")
        ->toContain('sudo serveros-panel bind all');

    shell_exec('rm -rf '.escapeshellarg($dir));
});
