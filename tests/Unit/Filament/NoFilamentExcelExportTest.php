<?php

use Symfony\Component\Finder\Finder;

// openspout is left out on purpose (docs/SECURITY.md §9), and Filament's own export needs it.
it('does not use Filament exports or openspout', function () {
    $hits = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 3).'/app') as $file) {
        if (preg_match('/Filament\\\\Actions\\\\(Export(Bulk)?Action|Exports)\b|OpenSpout\\\\/', $file->getContents())) {
            $hits[] = $file->getRelativePathname();
        }
    }

    expect($hits)->toBe([]);
});
