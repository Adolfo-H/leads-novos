<?php

it('separates compiled views by the actual application path', function () {
    $expected = storage_path('framework/views-runtime/runtime-'.substr(hash('sha256', base_path()), 0, 16));

    expect(config('view.compiled'))->toBe($expected);
    expect(config('view.paths'))->toBe([resource_path('views')]);
    expect(app('livewire.compiler')->cacheManager->cacheDirectory)->toBe($expected.'/livewire');
    expect(app('blade.compiler')->getCompiledPath(resource_path('views/welcome.blade.php')))
        ->toStartWith($expected.'/');
});

it('does not use the legacy shared directory as the compiled view namespace', function () {
    expect(config('view.compiled'))->not->toBe(storage_path('framework/views'));
    expect(config('view.compiled'))->toStartWith(storage_path('framework/views-runtime/runtime-'));
});
