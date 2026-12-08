<?php

// Livewire's generated classes store absolute paths. A bind mount may be
// visible from both WSL and Docker, so each application path needs its own
// compiled Blade/Livewire namespace. An explicit override remains supported.
return [
    'paths' => [resource_path('views')],
    'compiled' => env(
        'VIEW_COMPILED_PATH',
        storage_path('framework/views-runtime/runtime-'.substr(hash('sha256', base_path()), 0, 16)),
    ),
];
