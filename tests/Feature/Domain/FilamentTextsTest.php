<?php

declare(strict_types=1);

use Illuminate\Translation\FileLoader;

// T-218: building a form field while the panels boot loads Filament's texts too early, and the
// translator then remembers them as empty for the whole request (raw keys on every form).
it('has every Filament text loaded after boot', function () {
    /** @var FileLoader $loader */
    $loader = app('translator')->getLoader();
    $broken = [];
    $checked = 0;

    foreach ($loader->namespaces() as $namespace => $path) {
        if (! str_starts_with($namespace, 'filament')) {
            continue;
        }
        $root = $path.'/en/';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $group = substr($file->getPathname(), strlen($root), -4);
            $checked++;
            if (! is_array(trans("{$namespace}::{$group}"))) {
                $broken[] = "{$namespace}::{$group}";
            }
        }
    }

    expect($checked)->toBeGreaterThan(10)->and($broken)->toBe([]);
});

it('shows the real text on dropdowns and add buttons', function () {
    expect(__('filament-forms::components.select.placeholder'))->toBe('Select an option')
        ->and(__('filament-forms::components.repeater.actions.add.label', ['label' => 'item']))->toBe('Add to item');
});
