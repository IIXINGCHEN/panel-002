<?php

use App\Support\Integrations\Servers\CloudInit;
use Symfony\Component\Yaml\Yaml;

test('a new server’s install script deletes itself however the install ends, since it holds the join token', function () {
    $data = CloudInit::userData('web-1', 'curl -fsSL https://serveros.test/install.sh | bash -s -- --token=SECRET');

    expect($data)->toContain("trap 'rm -f /root/serveros-install.sh' EXIT")
        ->and(strpos($data, 'trap '))->toBeLessThan(strpos($data, 'set -e'))
        ->and(strpos($data, 'set -e'))->toBeLessThan(strpos($data, '--token=SECRET'));
});

test('a setup block runs after the ServerOS install, in the first start and in a server that’s already up', function () {
    $setup = "echo one\ncat <<'END'\n  indented: yes\n\nEND";
    $lines = explode("\n", rtrim(Yaml::parse(CloudInit::userData('web-1', 'install-serveros', $setup))['write_files'][0]['content']));

    expect(array_slice($lines, -6))->toBe(['install-serveros', ...explode("\n", $setup)])
        ->and(CloudInit::script('install-serveros', $setup))->toEndWith("\ninstall-serveros\n{$setup}\n")
        ->and(CloudInit::userData('web-1', 'install-serveros', ''))->toBe(CloudInit::userData('web-1', 'install-serveros'))
        ->and(CloudInit::script('install-serveros'))->toEndWith("\ninstall-serveros\n");
});
