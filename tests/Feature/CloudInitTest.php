<?php

use App\Support\Integrations\Servers\CloudInit;

test('a new server’s install script deletes itself however the install ends, since it holds the join token', function () {
    $data = CloudInit::userData('web-1', 'curl -fsSL https://serveros.test/install.sh | bash -s -- --token=SECRET');

    expect($data)->toContain("trap 'rm -f /root/serveros-install.sh' EXIT")
        ->and(strpos($data, 'trap '))->toBeLessThan(strpos($data, 'set -e'))
        ->and(strpos($data, 'set -e'))->toBeLessThan(strpos($data, '--token=SECRET'));
});
