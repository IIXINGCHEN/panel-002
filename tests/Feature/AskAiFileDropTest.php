<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Dropping files on the page (Drop to deploy) and on the Ask AI panel (attach images) is front-end
// only and the repo has no Vue or browser test setup, so the drag handlers and the attach rules
// (createFileDropZone, createDeployDrop, attachImages) are tested in node with fake drag events.
it('sends a drop to the Ask AI panel or to deploy, attaches images and refuses other files', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/file-drag.test.mjs']);
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
});
