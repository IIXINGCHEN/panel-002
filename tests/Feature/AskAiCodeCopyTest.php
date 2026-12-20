<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The copy button under an Ask AI code block is front-end only and the repo has no Vue or
// browser test setup, so its logic (showAnswer, createCodeCopier) is tested in node on jsdom.
it('adds copy buttons only to plain code blocks, without editing sanitised HTML, and copies them as written', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/code-copy.test.mjs']);
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
});
