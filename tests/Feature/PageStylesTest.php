<?php

use Symfony\Component\Finder\Finder;

test('no class makes the browser style the whole page again for every change to it', function () {
    // group-has-* and peer-has-* put :has() on something that isn't the element itself, and browsers answer
    // that by going over every element whenever one comes or goes: 12 ms for each on a full page.
    $found = [];
    foreach (Finder::create()->files()->in(resource_path('js'))->name(['*.vue', '*.ts', '*.tsx']) as $file) {
        if (preg_match('/\b(group|peer)-has-/', $file->getContents()) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect($found)->toBe([]);
});
