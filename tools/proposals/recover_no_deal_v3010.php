<?php

use App\Services\Proposals\ProposalCrmVisibilityV3010;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$mode = $argv[1] ?? 'preview';
if (! in_array($mode, ['preview', 'apply'], true)) {
    exit(1);
}
$result = app(ProposalCrmVisibilityV3010::class)->recover($mode === 'apply');
echo json_encode(['modo' => $mode, ...$result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
if ($result['unclassified'] > 0) {
    echo "ATENÇÃO: registros sem evidência suficiente do status anterior permanecem com a situação formal; confira-os manualmente.\n";
}
