<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/**
 * Livewire 4 maps these `$wire` names to its own helpers (`commit` → `$commit`, a bare refresh, and so on),
 * so `wire:click="commit"` never reaches a component method called commit(). That silently broke the web
 * "Import now" button (Akash 22 Dec). No view may call a component method by one of these names.
 */
it('does not call component methods that Livewire reserves on $wire', function () {
    $reserved = ['on', 'el', 'id', 'js', 'get', 'set', 'refs', 'call', 'hook', 'watch', 'dirty', 'effect', 'commit',
        'errors', 'island', 'upload', 'entangle', 'dispatch', 'intercept', 'interceptAction', 'interceptMessage',
        'interceptRequest', 'dispatchTo', 'dispatchSelf', 'dispatchEl', 'dispatchRef', 'removeUpload', 'cancelUpload',
        'uploadMultiple'];
    $pattern = '/wire:(?:click|submit|change|blur|keydown|keyup|input)[^=]*="\s*('.implode('|', $reserved).')\s*(?:\(|")/';

    $offenders = [];
    foreach (File::allFiles(resource_path('views')) as $file) {
        if (preg_match_all($pattern, $file->getContents(), $m)) {
            $offenders[] = $file->getRelativePathname().': '.implode(', ', array_unique($m[1]));
        }
    }

    expect($offenders)->toBe([]);
});
