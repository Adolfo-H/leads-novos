<?php

// CLI only. All writes are to local append-only proposal events and a private report.
use App\Services\Proposals\ProposalCommercialStatusV30;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $mode = $argv[1] ?? 'preview';
    if (! in_array($mode, ['preview', 'apply'], true) || ($mode === 'apply' && ($argv[2] ?? '') !== 'CONCILIAR_STATUS_V30')) {
        throw new RuntimeException('Use preview ou apply CONCILIAR_STATUS_V30.');
    }
    $token = (string) config('services.hubspot.access_token', '');
    if ($token === '') {
        throw new RuntimeException('Token HubSpot não configurado.');
    }
    $svc = app(ProposalCommercialStatusV30::class);
    $disk = Storage::disk('local');
    $dir = 'proposals/status-audit-v30_2';
    $disk->makeDirectory($dir);
    $lock = fopen($disk->path($dir.'/.scan.lock'), 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Outra conciliação V30 está em execução.');
    }
    chmod($disk->path($dir.'/.scan.lock'), 0600);
    $inventory = $svc->inventory();
    if ($inventory['documents'] === []) {
        throw new RuntimeException('Nenhum original local íntegro encontrado.');
    }
    echo 'Documentos íntegros: '.count($inventory['documents']).' | Inconsistentes: '.count($inventory['invalid']).PHP_EOL;
    // These IDs are drawn from the earlier audit. The fixed sample is limited to the same portal.
    $sample = [];
    $old = $disk->get('proposals/attachment-audit-v29/latest.json');
    if (is_string($old)) {
        $prior = json_decode($old, true);
        foreach ($prior['errors'] ?? [] as $e) {
            $id = (string) ($e['id'] ?? '');
            if (($e['scope'] ?? '') === 'file' && preg_match('/^[1-9][0-9]{0,29}$/D', $id) === 1) {
                $sample[] = $id;
            }
        }
    }
    if ((string) config('services.hubspot.portal_id', '') === '21358298') {
        $sample = ['68314703172', '66237555888', '184051315043', ...$sample];
    }
    $sample = array_slice(array_values(array_unique($sample)), 0, 3);
    $process = new Process(['python3', __DIR__.'/attachment_scan_v30.py'], base_path());
    $process->setInput(json_encode(['token' => $token, 'documents' => $inventory['documents'], 'preflight_ids' => $sample], JSON_THROW_ON_ERROR));
    unset($token);
    $process->setTimeout(14400);
    $process->run(static function (string $type, string $buffer): void {
        if ($type === Process::ERR) {
            fwrite(STDERR, $buffer);
        }
    });
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Scanner interrompido. Nenhum status alterado.');
    }
    $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($report) || ($report['version'] ?? null) !== 30 || ! is_array($report['errors'] ?? null)) {
        throw new RuntimeException('Relatório inválido.');
    }
    $report['local_invalid'] = $inventory['invalid'];
    $report['complete'] = ($report['complete'] ?? false) === true && $inventory['invalid'] === [];
    $path = $dir.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5)).'.json';
    // Retain the raw evidence privately before applying. No local filesystem paths or credentials are in the report.
    $report['reconciliation'] = $svc->process($report, false);
    if (! $disk->put($path, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) {
        throw new RuntimeException('Não foi possível gravar relatório privado.');
    }
    chmod($disk->path($path), 0600);
    if ($mode === 'apply') {
        // Do not turn a failed download into a negative status. Positive, full matches only.
        $report['reconciliation'] = $svc->process($report, true);
    }
    $encoded = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if (! $disk->put($path, $encoded)) {
        throw new RuntimeException('Falha ao atualizar relatório privado. Eventos eventualmente gravados permanecem auditáveis.');
    }
    chmod($disk->path($path), 0600);
    $tmp = $path.'.latest';
    if (! $disk->put($tmp, $encoded)) {
        throw new RuntimeException('Falha ao publicar relatório.');
    }
    chmod($disk->path($tmp), 0600);
    if (! rename($disk->path($tmp), $disk->path($dir.'/latest.json'))) {
        throw new RuntimeException('Falha ao publicar relatório.');
    }
    $r = $report['reconciliation'];
    $methods = [];
    foreach ($r['classified'] as $p) {
        foreach ($p['attachments'] as $m) {
            $methods[$m['method']] = ($methods[$m['method']] ?? 0) + 1;
        }
    }
    echo json_encode(['modo' => $mode, 'negocios_elegiveis' => $report['eligible_deals'], 'etapas' => $report['stage_counts'], 'anexos_encontrados' => $report['attachments_found'], 'anexos_conferidos' => $report['attachments_checked'], 'propostas_por_situacao' => $r['counts'], 'propostas_classificadas' => count($r['classified']), 'eventos_atualizados' => $r['changed'], 'correspondencias_por_metodo' => $methods, 'propostas_pendentes' => count($r['pending']), 'candidatos_texto' => count($report['candidates']), 'conflitos' => count($report['conflicts']), 'erros_de_acesso' => count($report['errors']), 'varredura_completa' => $report['complete'], 'relatorio' => $path], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
    if (! $report['complete']) {
        fwrite(STDERR, "ATENÇÃO: leitura parcial; somente correspondências integrais sem divergência conhecida foram consideradas. Não houve rebaixamento de status anterior divergente.\n");
    }
    flock($lock, LOCK_UN);
    fclose($lock);
} catch (Throwable $e) {
    // Only deliberate error messages, not exception details that could include credentials/paths.
    fwrite(STDERR, 'ERRO V30: '.($e::class === RuntimeException::class ? $e->getMessage() : get_class($e)).PHP_EOL);
    exit(1);
}
