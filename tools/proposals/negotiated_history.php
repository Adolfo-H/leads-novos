<?php

// Local administrative tool. Never calls pricing, SMTP, HubSpot or the number ledger.
use App\Services\Proposals\NegotiatedProposalTerms as Terms;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function agreementJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function agreementDigest(mixed $value): string
{
    return hash('sha256', agreementJson($value));
}

function agreementReadInput(): array
{
    $raw = stream_get_contents(STDIN, 1048577);
    if (! is_string($raw) || strlen($raw) > 1048576) {
        throw new RuntimeException('Catálogo inválido ou muito grande.');
    }
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! is_array($data['records'] ?? null) || ! array_is_list($data['records']) || count($data['records']) < 1 || count($data['records']) > 50) {
        throw new RuntimeException('Catálogo inválido.');
    }

    return $data['records'];
}

function agreementOriginal(int $proposalId, array $terms): object
{
    $matches = DB::table('ec_proposal_documents')->where('sha256', $terms['document_sha256'])->lockForUpdate()->get();
    $doc = $matches->count() === 1 ? $matches->first() : null;
    if (! $doc || (int) $doc->proposal_id !== $proposalId || ! in_array($doc->kind, ['historical_pdf', 'historical_original'], true) || $doc->mime !== 'application/pdf' || ($doc->service !== null && $doc->service !== $terms['service'])) {
        throw new RuntimeException('PDF original não localizado de forma inequívoca no registro #'.$proposalId.'. Nenhum dado alterado.');
    }
    $disk = Storage::disk('local');
    $root = realpath($disk->path(''));
    $path = realpath($disk->path($doc->storage_path));
    if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR) || ! is_file($path) || filesize($path) !== (int) $doc->bytes || hash_file('sha256', $path) !== $terms['document_sha256']) {
        throw new RuntimeException('Integridade física do PDF divergente no registro #'.$proposalId.'.');
    }

    return $doc;
}

function agreementMetadata(int $id): ?array
{
    $row = DB::table('ec_proposal_history_metadata')->where('proposal_id', $id)->lockForUpdate()->first();

    return $row === null ? null : (array) $row;
}

function agreementPlan(array $records): array
{
    $plan = [];
    $seenHashes = [];
    foreach ($records as $record) {
        if (! is_array($record)) {
            throw new RuntimeException('Registro inválido no catálogo.');
        }
        $id = $record['proposal_id'] ?? null;
        $terms = Terms::validate($record['terms'] ?? null);
        if (! is_int($id) || $id <= 0 || isset($plan[$id]) || isset($seenHashes[$terms['document_sha256']])) {
            throw new RuntimeException('Registro ou PDF duplicado no catálogo.');
        }
        $seenHashes[$terms['document_sha256']] = true;
        $proposal = DB::table('ec_proposals')->where('id', $id)->lockForUpdate()->first();
        if (! $proposal || $proposal->origin !== 'imported' || $proposal->status === 'generating' || json_decode((string) $proposal->service_codes, true) !== [$terms['service']]) {
            throw new RuntimeException('Registro #'.$id.' não corresponde a uma proposta histórica do serviço indicado.');
        }
        $doc = agreementOriginal($id, $terms);
        $before = agreementMetadata($id);
        if ($before !== null && $before['document_sha256'] !== $terms['document_sha256']) {
            throw new RuntimeException('Metadados existentes apontam para outro PDF no registro #'.$id.'.');
        }
        $evidence = $before === null ? [] : json_decode((string) $before['evidence'], true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($evidence)) {
            throw new RuntimeException('Evidências anteriores inválidas; revisão manual necessária.');
        }
        // Previous extraction evidence is preserved. The reviewed source takes precedence only in its own projection.
        $evidence[Terms::KEY] = $terms;
        $identity = is_array($evidence['identity_v3'] ?? null) ? $evidence['identity_v3'] : [];
        $evidence['identity_v3'] = array_replace($identity, ['client_legal_name' => $terms['client'], 'recipient_name' => $terms['contact'], 'responsible_name' => $terms['responsible_name'], 'responsible_email' => $terms['responsible_email']]);
        $fields = [
            'proposal_id' => $id, 'document_sha256' => $terms['document_sha256'], 'title' => $terms['title'], 'document_name' => $doc->original_name,
            'historic_year' => $terms['historic_year'], 'historic_number' => $terms['historic_number'], 'issued_on' => $terms['issued_on'],
            'responsible_name' => $terms['responsible_name'], 'responsible_email' => $terms['responsible_email'], 'recipient_email' => $terms['recipient_email'],
            'monthly_amount' => Terms::decimal($terms['monthly_cents']), 'one_time_amount' => $terms['setup_cents'] === null ? null : Terms::decimal($terms['setup_cents']),
            'services' => agreementJson([$terms['service']]), 'extraction_status' => 'extracted', 'evidence' => agreementJson($evidence),
        ];
        if ($before === null) {
            $fields += ['calculation' => null, 'commercial_status' => 'sent_history', 'crm_company_id' => null, 'crm_deal_id' => null, 'crm_stage' => null, 'crm_match' => 'unmatched'];
        }
        $same = $before !== null;
        if ($same) {
            foreach ($fields as $key => $value) {
                $old = $before[$key] ?? null;
                if (in_array($key, ['services', 'evidence'], true)) {
                    $equal = json_decode((string) $old, true) === json_decode((string) $value, true);
                } else {
                    $equal = $old === null || $value === null ? $old === $value : (string) $old === (string) $value;
                }
                if (! $equal) {
                    $same = false;
                    break;
                }
            }
        }
        $plan[$id] = ['terms' => $terms, 'before' => $before, 'fields' => $fields, 'same' => $same, 'local_name' => $proposal->client_name, 'proposal_state' => agreementDigest((array) $proposal), 'document_id' => (int) $doc->id];
    }
    ksort($plan);

    return $plan;
}

function agreementBackupPath(string $batch): string
{
    if (preg_match('/^[a-f0-9-]{36}$/D', $batch) !== 1) {
        throw new RuntimeException('Identificador de backup inválido.');
    }

    return 'proposals/negotiated-agreement-backups/'.$batch.'.json';
}

function agreementBackupWrite(string $batch, array $data): void
{
    $disk = Storage::disk('local');
    $path = agreementBackupPath($batch);
    if ($disk->exists($path) || ! $disk->put($path, agreementJson($data))) {
        throw new RuntimeException('Não foi possível preservar o backup; transação cancelada.');
    }
    if (! chmod($disk->path($path), 0600)) {
        throw new RuntimeException('Não foi possível restringir o backup privado.');
    }
}

function agreementEvent(int $id, string $event, string $batch, string $hash): void
{
    DB::table('ec_proposal_events')->insert(['proposal_id' => $id, 'event' => $event, 'actor_id' => null, 'metadata' => agreementJson(['batch' => $batch, 'document_sha256' => $hash, 'source' => 'conferencia_documental_local']), 'created_at' => now('UTC')]);
}

function agreementReport(array $plan): void
{
    foreach ($plan as $id => $item) {
        $t = $item['terms'];
        echo '#'.$id.' | '.$t['title'].' | Cliente no PDF: '.$t['client'].' | Cadastro preservado: '.$item['local_name'].PHP_EOL;
        echo '  Mensalidade: '.Terms::money($t['monthly_cents']).' | Implantação: '.($t['setup_cents'] === null ? 'não prevista no cronograma' : Terms::money($t['setup_cents'])).' | Total: '.Terms::money($t['total_cents']).PHP_EOL;
        foreach ($t['payment_totals'] as $month => $cents) {
            echo '  Pagamento previsto '.Terms::month($month).': '.Terms::money($cents).PHP_EOL;
        }
        echo $item['same'] ? "  Já conferida; sem nova gravação.\n" : "  Correção documental pendente.\n";
    }
}

// Caller holds proposal/document/metadata locks inside a DB transaction.
function agreementApplyPlan(array $plan): array
{
    $batch = (string) Str::uuid();
    $backup = [];
    foreach ($plan as $id => $item) {
        if ($item['same']) {
            continue;
        }
        $fields = $item['fields'] + ['updated_at' => now('UTC')];
        DB::table('ec_proposal_history_metadata')->updateOrInsert(['proposal_id' => $id], $fields);
        $after = agreementMetadata($id);
        if ($after === null) {
            throw new RuntimeException('Não foi possível reler o registro atualizado.');
        }
        $backup[$id] = ['terms' => $item['terms'], 'before' => $item['before'], 'after_digest' => agreementDigest($after), 'proposal_state' => $item['proposal_state']];
        agreementEvent($id, 'negotiated_document_review_v1', $batch, $item['terms']['document_sha256']);
    }
    if ($backup !== []) {
        agreementBackupWrite($batch, ['version' => 1, 'records' => $backup]);
    }

    return ['batch' => $backup === [] ? null : $batch, 'count' => count($backup)];
}

// Allow Pest to exercise the exact functions without re-bootstrapping Laravel.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $mode = $argv[1] ?? '';
    if (in_array($mode, ['preview', 'apply'], true)) {
        $records = agreementReadInput();
        // Preview and application calculate the same complete plan; the token also binds the previous DB snapshot.
        DB::transaction(function () use ($mode, $records, $argv): void {
            $plan = agreementPlan($records);
            $digest = agreementDigest($plan);
            if ($mode === 'preview') {
                agreementReport($plan);
                echo 'PLANO: '.$digest.PHP_EOL;
                echo "SIMULAÇÃO: nenhuma gravação.\n";

                return;
            }
            if (($argv[2] ?? '') !== $digest || ($argv[3] ?? '') !== 'CONFIRMAR_ACORDOS') {
                throw new RuntimeException('Plano mudou ou falta confirmação. Gere nova prévia.');
            }
            $result = agreementApplyPlan($plan);
            if ($result['batch'] !== null) {
                echo 'Backup privado: '.$result['batch'].PHP_EOL;
            }
            echo 'Registros documentais atualizados: '.$result['count'].PHP_EOL;
        });
        if ($mode === 'apply') {
            echo "ACORDOS APLICADOS. PDFs, cadastro, aceite, CRM, tabela e numeração preservados.\n";
        }
    } elseif ($mode === 'restore') {
        $batch = $argv[2] ?? '';
        if (($argv[3] ?? '') !== 'RESTAURAR_ACORDOS') {
            throw new RuntimeException('Confirmação explícita da restauração necessária.');
        }
        $data = json_decode(Storage::disk('local')->get(agreementBackupPath($batch)), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! is_array($data['records'] ?? null) || $data['records'] === []) {
            throw new RuntimeException('Backup inválido.');
        }
        DB::transaction(function () use ($data, $batch): void {
            foreach ($data['records'] as $id => $record) {
                $id = (int) $id;
                $proposal = DB::table('ec_proposals')->where('id', $id)->lockForUpdate()->first();
                $terms = Terms::validate($record['terms']);
                agreementOriginal($id, $terms);
                if (! $proposal || agreementDigest((array) $proposal) !== $record['proposal_state'] || agreementDigest(agreementMetadata($id)) !== $record['after_digest']) {
                    throw new RuntimeException('Registro mudou após aplicação; restauração recusada: #'.$id);
                }
                if ($record['before'] === null) {
                    DB::table('ec_proposal_history_metadata')->where('proposal_id', $id)->delete();
                } else {
                    DB::table('ec_proposal_history_metadata')->where('proposal_id', $id)->update($record['before']);
                }
                agreementEvent($id, 'negotiated_document_restore_v1', $batch, $terms['document_sha256']);
            }
        });
        echo "Metadados anteriores restaurados; eventos de auditoria preservados.\n";
    } else {
        throw new RuntimeException('Use preview, apply ou restore.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'INTERROMPIDO: '.$e->getMessage().PHP_EOL);
    exit(1);
}
