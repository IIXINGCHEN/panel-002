<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('points the Cloudflare token buttons at the link and the prompt of the ticked extras', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/token-guide.test.mjs']);
    $process->mustRun();

    expect($process->isSuccessful())->toBeTrue();
});
