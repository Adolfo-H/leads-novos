<?php

// Run inside laravel.test as sail. No cache deletion or external operations.
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__, 2);

if ($root !== '/var/www/html') {
    fwrite(STDERR, "ERRO: execute este diagnostico dentro de laravel.test.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';

try {
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $framework = storage_path('framework');
    $parent = $framework.'/views-runtime';
    $expected = $parent.'/runtime-'.substr(hash('sha256', base_path()), 0, 16);
    $compiled = config('view.compiled');

    if (base_path() !== $root || config('view.paths') !== [resource_path('views')] || $compiled !== $expected) {
        throw new RuntimeException('Caminhos de views incompatíveis; revise config:clear e VIEW_COMPILED_PATH.');
    }

    if (! is_dir($framework) || realpath($framework) !== $framework || ! is_writable($framework)) {
        throw new RuntimeException('Diretorio framework ausente, redirecionado ou sem escrita.');
    }

    if (is_link($parent) || (file_exists($parent) && (! is_dir($parent) || ! is_writable($parent)))) {
        throw new RuntimeException('Diretorio pai de views invalido ou sem escrita.');
    }

    if (is_link($expected) || (file_exists($expected) && (! is_dir($expected) || ! is_writable($expected)))) {
        throw new RuntimeException('Namespace de views invalido ou sem escrita.');
    }

    if ($app->make('livewire.compiler')->cacheManager->cacheDirectory !== $expected.'/livewire') {
        throw new RuntimeException('Cache Livewire fora do namespace esperado.');
    }

    echo "OK: namespace Blade/Livewire do Docker; sem limpeza de cache.\n";
} catch (RuntimeException $exception) {
    // Only report the known checks, never configuration values or stack traces.
    fwrite(STDERR, "ERRO: runtime de views invalido. Confira caminhos, configuracao compilada e permissoes.\n");
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, "ERRO: nao foi possivel inicializar o diagnostico Laravel.\n");
    exit(1);
}
