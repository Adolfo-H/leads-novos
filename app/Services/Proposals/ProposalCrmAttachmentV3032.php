<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use DomainException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use stdClass;
use Throwable;

/** Attach only the individual official PDF, after the existing financial publication is confirmed. */
final class ProposalCrmAttachmentV3032
{
    public const FILE = 'pdf_file_v3032';

    public const NOTE = 'pdf_note_v3032';

    private const MAX_BYTES = 32 * 1024 * 1024;

    public static function enabled(): bool
    {
        return (bool) config('proposal_crm_v3027.attach_pdf', false);
    }

    public static function individual(EcProposal $proposal): bool
    {
        $services = $proposal->getAttribute('service_codes');

        return $proposal->origin !== 'imported' && $proposal->parent_id === null && (int) $proposal->revision === 0 && is_array($services) && count($services) === 1;
    }

    /** New publications enlist the two attachment steps in the same journal transaction. */
    public static function initialize(int $publicationId): void
    {
        foreach ([self::FILE, self::NOTE] as $key) {
            DB::table(ProposalCrmPublisherV3027::STEPS)->insertOrIgnore([
                'publication_id' => $publicationId, 'step' => $key, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public static function scheduled(int $publicationId): bool
    {
        return DB::table(ProposalCrmPublisherV3027::STEPS)->where('publication_id', $publicationId)->whereIn('step', [self::FILE, self::NOTE])->exists();
    }

    /** Called under the publisher's existing per-proposal lock. No create retry after an uncertain response. */
    public function attempt(User $actor, EcProposal $proposal, int $publicationId, string $dealId): string
    {
        abort_unless($actor->isCommercialManager(), 403);
        if (! self::enabled() || ! self::individual($proposal)) {
            return '';
        }
        $journalReady = false;
        try {
            $proposal = $proposal->fresh() ?? $proposal;
            $this->assertBinding($proposal, $publicationId, $dealId);
            self::initialize($publicationId);
            $journalReady = true;
            $pdf = $this->officialPdf($proposal);
            $fileStep = $this->step($publicationId, self::FILE);
            $noteStep = $this->step($publicationId, self::NOTE);
            $existing = $this->findAttached($dealId, $pdf);
            if ($existing !== null) {
                $this->assertJournalId($fileStep, $existing['file']);
                $this->assertJournalId($noteStep, $existing['note']);
                $this->finish($fileStep, $existing['file']);
                $this->finish($noteStep, $existing['note']);

                return 'PDF oficial confirmado nos Anexos do negócio HubSpot.';
            }
            // Never recreate a confirmed/maybe-created note just because association indexing is delayed.
            if ($noteStep->remote_id !== null || in_array($noteStep->state, ['sending', 'complete'], true)) {
                throw new DomainException('Anexo anteriormente enviado ainda não localizado no negócio. Confira os Anexos; nenhuma nota será duplicada.');
            }
            $fileId = $this->prepareFile($fileStep, $pdf);
            // Re-read the target before creating the note, including a possible manual attachment.
            $this->assertBinding($proposal, $publicationId, $dealId);
            $existing = $this->findAttached($dealId, $pdf);
            if ($existing !== null) {
                $this->assertJournalId($this->step($publicationId, self::FILE), $existing['file']);
                $this->assertJournalId($noteStep, $existing['note']);
                $this->finish($noteStep, $existing['note']);

                return 'PDF oficial já existente nos Anexos do negócio HubSpot.';
            }
            $this->claim($noteStep);
            $payload = [
                'properties' => [
                    'hs_timestamp' => now('UTC')->toIso8601String(),
                    'hs_note_body' => 'Proposta comercial oficial emitida pelo Prospector ExportControl: '.$pdf['name'].'. Referência do PDF: '.$pdf['sha'].'.',
                    'hs_attachment_ids' => $fileId,
                ],
                'associations' => [[
                    'to' => ['id' => $dealId],
                    'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 214]],
                ]],
            ];
            try {
                $response = $this->client()->asJson()->post($this->url('/crm/v3/objects/notes'), $payload);
            } catch (Throwable) {
                throw new DomainException('Resposta da criação da observação incerta. Use Verificar PDF; não será repetida automaticamente.');
            }
            $noteId = $this->acceptCreate($noteStep, $response, 'observação');
            $existing = $this->findAttached($dealId, $pdf);
            if ($existing === null || $existing['note'] !== $noteId || $existing['file'] !== $fileId) {
                throw new DomainException('Observação criada, mas vínculo do anexo ainda não confirmado. Use Verificar PDF.');
            }
            $this->finish($noteStep, $noteId);

            return 'PDF oficial anexado e confirmado no negócio HubSpot.';
        } catch (Throwable $e) {
            $message = $e instanceof DomainException ? mb_substr($e->getMessage(), 0, 600) : 'Falha ao conferir ou registrar o anexo. Use Verificar PDF.';
            try {
                // Keep financial publication complete and preserve the durable state of the attachment steps.
                if ($journalReady) {
                    DB::table(ProposalCrmPublisherV3027::STEPS)->where('publication_id', $publicationId)->where('step', self::NOTE)->update(['error' => $message, 'updated_at' => now()]);
                }
            } catch (Throwable) {
                // A failed audit write cannot undo issuance or the existing deal.
            }

            return 'PDF original preservado. Anexo HubSpot pendente: '.$message;
        }
    }

    private function assertBinding(EcProposal $proposal, int $publicationId, string $dealId): void
    {
        $fresh = $proposal->fresh() ?? $proposal;
        $pub = DB::table(ProposalCrmPublisherV3027::PUBLICATIONS)->where('id', $publicationId)->where('proposal_id', $fresh->id)->first();
        $company = $fresh->hubspot_company_id ? HubSpotCompany::query()->find($fresh->hubspot_company_id) : null;
        $deal = $fresh->hubspot_deal_id ? HubSpotDeal::query()->find($fresh->hubspot_deal_id) : null;
        if (! self::individual($fresh) || ! (bool) $fresh->getAttribute('crm_publish') || ! in_array($fresh->status, ['issued', 'sent'], true) || $pub === null || $pub->state !== 'complete' || $this->id($pub->deal_external_id) !== $dealId || $company === null || $deal === null || $this->id($company->hubspot_id) !== $this->id($pub->company_external_id) || $this->id($deal->hubspot_id) !== $dealId || ProposalCrmDecisionV309::detail((int) $fresh->id)['mode'] === 'none' || ! ProposalCrmDecisionV309::associated((int) $company->id, (int) $deal->id)) {
            throw new DomainException('Negócio ou vínculo atual não confirmado para esta proposta. Anexo bloqueado.');
        }
        $remote = $this->read('/crm/v3/objects/deals/'.$dealId.'?properties=deal_currency_code,hs_is_closed');
        if ($this->id($remote['id'] ?? null) !== $dealId || ($remote['properties']['deal_currency_code'] ?? null) !== 'BRL' || ! in_array($remote['properties']['hs_is_closed'] ?? null, [false, 'false'], true)) {
            throw new DomainException('Identidade, moeda ou situação do negócio não confirmada. Anexo bloqueado.');
        }
        $links = $this->read('/crm/v4/objects/deals/'.$dealId.'/associations/companies?limit=500');
        $rows = $this->rows($links);
        foreach ($rows as $row) {
            if ($this->id($row['toObjectId'] ?? null) !== (string) $company->hubspot_id) {
                continue;
            }
            if (count($rows) === 1) {
                return;
            }
            foreach ((array) ($row['associationTypes'] ?? []) as $type) {
                if (is_array($type) && ($type['category'] ?? null) === 'HUBSPOT_DEFINED' && (int) ($type['typeId'] ?? 0) === 5) {
                    return;
                }
            }
        }
        throw new DomainException('A empresa não é a associação principal/única do negócio. Anexo bloqueado.');
    }

    /** @return array{name:string,folder:string,path:string,bytes:string,sha:string,md5:string,size:int} */
    private function officialPdf(EcProposal $proposal): array
    {
        $services = $proposal->getAttribute('service_codes');
        $numbers = $proposal->getAttribute('proposal_numbers');
        $public = (string) $proposal->getAttribute('public_id');
        if (! is_array($services) || count($services) !== 1 || ! is_string($service = reset($services)) || ! in_array($service, ProposalPricing::OFFICIAL, true) || ! is_array($numbers) || ! isset($numbers[$service]) || ! ctype_digit((string) $numbers[$service]) || ! preg_match('/^[a-f0-9-]{36}$/iD', $public)) {
            throw new DomainException('Identificação oficial do serviço ou número não confirmada.');
        }
        $docs = $proposal->documents()->where('kind', 'proposal_pdf')->get();
        if ($docs->count() !== 1) {
            throw new DomainException('PDF individual ausente ou ambíguo. Nenhum anexo enviado.');
        }
        $doc = $docs->firstOrFail();
        $name = (string) $doc->original_name;
        $path = (string) $doc->storage_path;
        $sha = strtolower((string) $doc->sha256);
        $size = (int) $doc->bytes;
        if ($doc->service !== $service || $doc->mime !== 'application/pdf' || ! preg_match('/^[A-Za-z0-9_-]{1,180}\.pdf$/iD', $name) || ! str_starts_with($path, 'proposals/'.$public.'/') || str_contains($path, '..') || str_contains($path, '\\') || $size < 1 || $size > self::MAX_BYTES || ! preg_match('/^[a-f0-9]{64}$/D', $sha)) {
            throw new DomainException('Metadados do PDF oficial não conferem.');
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($path) || $disk->size($path) !== $size) {
            throw new DomainException('PDF original não encontrado ou tamanho divergente.');
        }
        $bytes = $disk->get($path);
        if (! is_string($bytes) || strlen($bytes) !== $size || ! str_starts_with($bytes, '%PDF-') || ! hash_equals($sha, hash('sha256', $bytes))) {
            throw new DomainException('Integridade SHA-256 do PDF original não confirmada.');
        }
        $folder = '/Prospector/Propostas/'.$public;

        return ['name' => $name, 'folder' => $folder, 'path' => $folder.'/'.$name, 'bytes' => $bytes, 'sha' => $sha, 'md5' => md5($bytes), 'size' => $size];
    }

    /** Compare remote metadata, never filenames alone. MD5 is the checksum exposed by the Files API.
     *
     * @param  array<string,mixed>  $meta
     */
    public static function sameFile(array $meta, string $md5, int $size): bool
    {
        return ($meta['archived'] ?? null) === false && strtolower((string) ($meta['extension'] ?? '')) === 'pdf' && (string) ($meta['size'] ?? '') === (string) $size && is_string($meta['fileMd5'] ?? null) && hash_equals($md5, strtolower($meta['fileMd5']));
    }

    /** @param array<string,mixed> $meta */
    private function requirePrivate(array $meta): void
    {
        if (! in_array($meta['access'] ?? null, ['PRIVATE', 'HIDDEN_PRIVATE', 'SENSITIVE', 'HIDDEN_SENSITIVE'], true)) {
            throw new DomainException('PDF correspondente encontrado sem privacidade confirmada. Confira o arquivo existente; não será duplicado.');
        }
    }

    /** @param array{name:string,folder:string,path:string,bytes:string,sha:string,md5:string,size:int} $pdf
     * @return array{file:string,note:string}|null
     */
    private function findAttached(string $dealId, array $pdf): ?array
    {
        $links = $this->read('/crm/v4/objects/deals/'.$dealId.'/associations/notes?limit=500');
        $rows = $this->rows($links);
        if (count($rows) > 100) {
            throw new DomainException('Negócio com mais de 100 observações. Conferência manual de anexos necessária.');
        }
        $matches = [];
        $files = [];
        foreach ($rows as $row) {
            $noteId = $this->id($row['toObjectId'] ?? null);
            if ($noteId === null) {
                throw new DomainException('Associação de observação inválida.');
            }
            $note = $this->read('/crm/v3/objects/notes/'.$noteId.'?properties=hs_attachment_ids,hs_note_body');
            if ($this->id($note['id'] ?? null) !== $noteId || ($note['archived'] ?? null) !== false) {
                throw new DomainException('Observação não confirmada.');
            }
            $attached = $note['properties']['hs_attachment_ids'] ?? '';
            if (! is_string($attached)) {
                throw new DomainException('Lista de anexos da observação inválida.');
            }
            foreach (array_unique(array_filter(explode(';', $attached), static fn (string $value): bool => trim($value) !== '')) as $raw) {
                $fileId = $this->id(trim($raw));
                if ($fileId === null) {
                    throw new DomainException('ID de anexo inválido.');
                }
                if (! isset($files[$fileId])) {
                    if (count($files) >= 100) {
                        throw new DomainException('Muitos anexos existentes. Conferência manual necessária.');
                    }
                    $files[$fileId] = $this->fileMeta($fileId);
                }
                $meta = $files[$fileId];
                if (self::sameFile($meta, $pdf['md5'], $pdf['size'])) {
                    $this->requirePrivate($meta);
                    $matches[$noteId.':'.$fileId] = ['file' => $fileId, 'note' => $noteId];
                } elseif (strcasecmp(basename((string) ($meta['path'] ?? '')), $pdf['name']) === 0 || strcasecmp((string) ($meta['name'] ?? ''), pathinfo($pdf['name'], PATHINFO_FILENAME)) === 0) {
                    throw new DomainException('Já há um anexo com o nome desta proposta, mas sem conteúdo idêntico confirmado. Confira manualmente.');
                }
            }
        }
        if (count($matches) > 1) {
            throw new DomainException('Mais de uma observação contém o PDF correspondente. Nenhum novo anexo será criado.');
        }

        return array_values($matches)[0] ?? null;
    }

    /** @param array{name:string,folder:string,path:string,bytes:string,sha:string,md5:string,size:int} $pdf */
    private function prepareFile(stdClass $step, array $pdf): string
    {
        $fileId = $this->id($step->remote_id);
        if ($fileId !== null) {
            $this->verifyFile($fileId, $pdf);
            $this->finish($step, $fileId);

            return $fileId;
        }
        $result = $this->read('/files/v3/files/search?'.http_build_query(['path' => $pdf['path'], 'limit' => 100], '', '&', PHP_QUERY_RFC3986));
        $found = [];
        foreach ($this->rows($result) as $row) {
            if (($row['path'] ?? null) !== $pdf['path']) {
                continue;
            }
            $id = $this->id($row['id'] ?? null);
            if ($id === null) {
                throw new DomainException('Pesquisa retornou arquivo sem identidade confirmada.');
            }
            $this->verifyFile($id, $pdf);
            $found[] = $id;
        }
        if (count($found) > 1) {
            throw new DomainException('Arquivos duplicados na pasta da proposta. Confira manualmente.');
        }
        if (count($found) === 1) {
            $this->finish($step, $found[0]);

            return $found[0];
        }
        if (in_array($step->state, ['sending', 'complete'], true)) {
            throw new DomainException('Upload anterior incerto ou arquivo removido. Verifique novamente; nenhum arquivo será duplicado.');
        }
        $this->claim($step);
        try {
            // No asJson() for the multipart upload; no token is sent to a file hosting URL.
            $response = $this->client()->timeout(30)->attach('file', $pdf['bytes'], $pdf['name'], ['Content-Type' => 'application/pdf'])->post($this->url('/files/v3/files'), [
                'folderPath' => $pdf['folder'], 'fileName' => $pdf['name'],
                'options' => json_encode(['access' => 'PRIVATE', 'overwrite' => false, 'duplicateValidationScope' => 'EXACT_FOLDER', 'duplicateValidationStrategy' => 'RETURN_EXISTING'], JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable) {
            throw new DomainException('Resposta do upload incerta. Confira novamente; nenhum arquivo será duplicado.');
        }
        $fileId = $this->acceptCreate($step, $response, 'arquivo');
        $this->verifyFile($fileId, $pdf);
        $this->finish($step, $fileId);

        return $fileId;
    }

    /** @return array<string,mixed> */
    private function fileMeta(string $id): array
    {
        $meta = $this->read('/files/v3/files/'.$id);
        if ($this->id($meta['id'] ?? null) !== $id) {
            throw new DomainException('Identidade do arquivo remoto não confirmada.');
        }

        return $meta;
    }

    /** @param array{name:string,folder:string,path:string,bytes:string,sha:string,md5:string,size:int} $pdf */
    private function verifyFile(string $id, array $pdf): void
    {
        $meta = $this->fileMeta($id);
        if (! self::sameFile($meta, $pdf['md5'], $pdf['size'])) {
            throw new DomainException('Arquivo remoto não corresponde aos bytes da proposta oficial.');
        }
        $this->requirePrivate($meta);
    }

    private function assertJournalId(stdClass $step, string $id): void
    {
        if ($step->remote_id !== null && $this->id($step->remote_id) !== $id) {
            throw new DomainException('Anexo encontrado diverge do ID anteriormente registrado. Confira manualmente.');
        }
    }

    private function step(int $publicationId, string $key): stdClass
    {
        return DB::table(ProposalCrmPublisherV3027::STEPS)->where('publication_id', $publicationId)->where('step', $key)->firstOrFail();
    }

    private function claim(stdClass $step): void
    {
        if (DB::transactionLevel() !== 0 || DB::table(ProposalCrmPublisherV3027::STEPS)->where('id', $step->id)->whereNull('remote_id')->whereIn('state', ['pending', 'rejected'])->update(['state' => 'sending', 'error' => null, 'updated_at' => now()]) !== 1) {
            throw new DomainException('Criação já iniciada ou operação em transação. Não será repetida.');
        }
    }

    private function acceptCreate(stdClass $step, Response $response, string $kind): string
    {
        if (! $response->successful()) {
            $status = $response->status();
            if (in_array($status, [400, 401, 403, 404, 422, 429], true)) {
                DB::table(ProposalCrmPublisherV3027::STEPS)->where('id', $step->id)->update(['state' => 'rejected', 'error' => 'HTTP '.$status, 'updated_at' => now()]);
            }
            throw new DomainException('HubSpot recusou ou não confirmou '.$kind.' (HTTP '.$status.'). Confira files.write, files.read e as permissões CRM do aplicativo e use Verificar PDF.');
        }
        $id = $this->id($response->json('id'));
        if ($id === null) {
            throw new DomainException('Criação sem ID confirmado; não será repetida automaticamente.');
        }
        // Do not mark complete until verified by GET and, for notes, by the exact deal association.
        DB::table(ProposalCrmPublisherV3027::STEPS)->where('id', $step->id)->update(['remote_id' => $id, 'updated_at' => now()]);

        return $id;
    }

    private function finish(stdClass $step, string $id): void
    {
        $this->assertJournalId($step, $id);
        DB::table(ProposalCrmPublisherV3027::STEPS)->where('id', $step->id)->update(['state' => 'complete', 'remote_id' => $id, 'error' => null, 'updated_at' => now()]);
    }

    /** @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private function rows(array $data): array
    {
        if (! is_array($data['results'] ?? null) || isset($data['paging']['next'])) {
            throw new DomainException('Consulta incompleta de arquivos ou associações. Nenhum novo anexo enviado.');
        }
        $rows = [];
        foreach ($data['results'] as $row) {
            if (! is_array($row)) {
                throw new DomainException('Resultado remoto inválido.');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private function read(string $path): array
    {
        try {
            $response = $this->client()->get($this->url($path));
        } catch (Throwable) {
            throw new DomainException('Consulta ao HubSpot indisponível. Use Verificar PDF.');
        }
        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            throw new DomainException('Consulta de anexo/negócio não confirmada (HTTP '.$response->status().'). Confira files.read e files.ui_hidden.read.');
        }

        return $data;
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('services.hubspot.base_url', 'https://api.hubapi.com'), '/');
        if ($base === '') {
            throw new DomainException('URL HubSpot não configurada.');
        }

        return $base.$path;
    }

    private function client(): PendingRequest
    {
        $token = trim((string) config('services.hubspot.access_token'));
        if ($token === '') {
            throw new DomainException('Token HubSpot não configurado.');
        }

        return Http::withToken($token)->acceptJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects' => false]);
    }

    private function id(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $value) === 1 ? (string) $value : null;
    }
}
