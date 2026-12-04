<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use stdClass;
use Throwable;

// EC_PHPSTAN_V3030B
/** Publish exclusively after successful local issuance. No retries of ambiguous POSTs. */
final class ProposalCrmPublisherV3027
{
    public const PUBLICATIONS = 'ec_proposal_crm_publications_v3027';

    public const STEPS = 'ec_proposal_crm_steps_v3027';

    public function eligible(EcProposal $proposal): bool
    {
        return (bool) $proposal->getAttribute('crm_publish') && $proposal->origin !== 'imported'
            && $proposal->parent_id === null && (int) $proposal->revision === 0
            && in_array($proposal->status, ['issued', 'sent'], true);
    }

    /** Returns a user-facing message; local PDF issuance is not rolled back on CRM failure. */
    public function publish(User $actor, EcProposal $proposal, bool $attachExisting = false): string
    {
        abort_unless($actor->isCommercialManager(), 403);
        $proposal = $proposal->fresh() ?? $proposal;
        if (! $this->eligible($proposal)) {
            return 'Publicação no CRM não solicitada ou indisponível para esta versão.';
        }
        if (! config('proposal_crm_v3027.enabled')) {
            return 'PDF preservado. Publicação no HubSpot desativada na configuração.';
        }
        $lock = Cache::lock('ec-proposal-crm-v3027:'.$proposal->id, 600);
        if (! $lock->get()) {
            return 'Publicação no HubSpot em andamento. Confira o detalhe.';
        }
        $publication = null;
        $alreadyComplete = false;
        try {
            $publication = DB::table(self::PUBLICATIONS)->where('proposal_id', $proposal->id)->first();
            // EC_DEAL_AMOUNT_V3031: completed publications can verify their amount, but never create again.
            $alreadyComplete = $publication?->state === 'complete';
            // EC_ANNUAL_AMOUNT_V3031B: only an existing journal may migrate a V30.31 subtotal.
            $hadPublication = $publication !== null;
            if (ProposalCrmDecisionV309::detail((int) $proposal->id)['mode'] === 'none') {
                throw new RuntimeException('Gestor confirmou ausência de negócio. Remova essa decisão antes de publicar.');
            }
            $company = $proposal->hubspot_company_id ? HubSpotCompany::query()->find($proposal->hubspot_company_id) : null;
            $companyId = $this->remoteId($company?->getAttribute('hubspot_id'));
            if ($company === null || $companyId === null) {
                throw new RuntimeException('Vincule a empresa real do HubSpot antes de publicar. Nenhuma empresa será criada automaticamente.');
            }
            $selected = $proposal->hubspot_deal_id ? HubSpotDeal::query()->find($proposal->hubspot_deal_id) : null;
            $selectedId = $this->remoteId($selected?->getAttribute('hubspot_id'));
            if ($proposal->hubspot_deal_id && $selectedId === null) {
                throw new RuntimeException('Negócio selecionado inválido. Confira o vínculo.');
            }
            // The same official proposal must still exist on disk (not merely a reserved number).
            $services = (array) $proposal->service_codes;
            foreach ($services as $service) {
                $doc = $proposal->documents()->where('kind', 'proposal_pdf')->where('service', $service)->first();
                if ($doc === null || ! Storage::disk('local')->exists((string) $doc->storage_path)) {
                    throw new RuntimeException('Há documento oficial ainda não registrado ou ausente. Nenhum novo negócio será publicado.');
                }
                $bytes = Storage::disk('local')->get((string) $doc->storage_path);
                if (! is_string($bytes) || ! hash_equals((string) $doc->sha256, hash('sha256', $bytes))) {
                    throw new RuntimeException('Integridade do documento oficial não confirmada.');
                }
            }
            if ($publication === null) {
                if ($selected !== null && EcProposal::query()->where('hubspot_deal_id', $selected->id)->where('id', '!=', $proposal->id)->whereNotIn('status', ['draft', 'generation_failed'])->exists()) {
                    throw new RuntimeException('Negócio já vinculado a outra proposta emitida ou histórica. Não serão adicionados itens automaticamente.');
                }
                $plan = ProposalCrmPlanV3027::build($proposal);
                $publication = $this->initialize($proposal, $companyId, $selectedId, $plan);
            }
            if ((string) $publication->company_external_id !== $companyId || ($selectedId !== null && ! in_array($selectedId, [$publication->selected_deal_external_id, $publication->deal_external_id], true))) {
                throw new RuntimeException('Vínculo alterado após iniciar publicação. Confira manualmente antes de continuar.');
            }
            $plan = json_decode((string) $publication->plan, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($plan) || ! is_array($plan['items'] ?? null)) {
                throw new RuntimeException('Plano de publicação inválido.');
            }
            // Explicit selected deal: verify primary/sole association, and never overwrite existing items.
            if ($alreadyComplete) {
                $dealId = $this->remoteId($publication->deal_external_id);
                if ($dealId === null || ($publication->selected_deal_external_id !== null && (string) $publication->selected_deal_external_id !== $dealId)) {
                    throw new RuntimeException('Negócio concluído sem identidade confirmada. Nenhuma criação será repetida.');
                }
                if ($publication->selected_deal_external_id === null && (string) $this->step($publication, 'deal')->remote_id !== $dealId) {
                    throw new RuntimeException('ID do negócio diverge do diário de publicação.');
                }
            } elseif ($publication->selected_deal_external_id !== null) {
                $dealId = (string) $publication->selected_deal_external_id;
            } else {
                $dealId = $this->createDeal($publication, $companyId, $plan, $actor);
            }
            DB::table(self::PUBLICATIONS)->where('id', $publication->id)->update(['deal_external_id' => $dealId, 'updated_at' => now()]);
            $publication->deal_external_id = $dealId;
            $remoteDeal = $this->readDeal($dealId);
            $this->verifyCompany($dealId, $companyId);
            $this->verifyOpenBrl($remoteDeal);

            // EC_CRM_LINK_EARLY_V3029: deal creation is confirmed independently of line-item publication.
            if ($publication->selected_deal_external_id === null) {
                $this->recordLink($actor, $proposal, $company, $dealId, $remoteDeal);
            }

            // Existing items without our exact marker might be older manual proposals.
            // Block rather than append a duplicate or remove someone else's data.
            $remoteItems = $this->dealItems($dealId);
            $knownSkus = array_column($plan['items'], 'hs_sku');
            foreach ($remoteItems as $item) {
                if (! in_array($item['properties']['hs_sku'] ?? null, $knownSkus, true)) {
                    throw new RuntimeException('Negócio já contém itens de linha de outra origem. Nenhum item será sobrescrito. Confira antes de prosseguir.');
                }
            }
            if (! $alreadyComplete) {
                foreach ($plan['items'] as $step => $props) {
                    if (! is_string($step) || ! is_array($props)) {
                        throw new RuntimeException('Item congelado inválido.');
                    }
                    $this->publishLine($publication, $dealId, $step, $props, $remoteItems);
                }
            }
            // Confirm every item by ID, association and financial values before recording success.
            $finalItems = $this->dealItems($dealId);
            foreach ($plan['items'] as $step => $props) {
                if (! is_string($step) || ! is_array($props)) {
                    throw new RuntimeException('Item congelado inválido.');
                }
                $matches = $this->matchingLines($finalItems, $props);
                $journalStep = $this->step($publication, $step);
                if (count($matches) !== 1 || $journalStep->state !== 'complete' || (string) $journalStep->remote_id !== $matches[0]) {
                    throw new RuntimeException('Itens ainda não confirmados no HubSpot. Use Verificar / continuar publicação; nenhuma criação concluída será repetida.');
                }
            }
            if (count($finalItems) !== count($plan['items'])) {
                throw new RuntimeException('Número de itens remotos diverge do plano. Confira no HubSpot.');
            }
            // V30.29: confirm selected deals after checking all their items.
            $this->recordLink($actor, $proposal, $company, $dealId, $remoteDeal);
            $this->syncDealAmountV3031($proposal, $companyId, $dealId, $plan['items'], $hadPublication);
            DB::table(self::PUBLICATIONS)->where('id', $publication->id)->update(['state' => 'complete', 'error' => null, 'updated_at' => now()]);

            // EC_CRM_PDF_V3032: financial publication is already complete; attachment is a separate recoverable step.
            $message = $alreadyComplete ? 'Negócio e itens de linha já publicados no HubSpot.' : 'Negócio e itens de linha publicados no HubSpot.';
            if (ProposalCrmAttachmentV3032::enabled() && ProposalCrmAttachmentV3032::individual($proposal)) {
                try {
                    $publicationId = (int) $publication->id;
                    if ($attachExisting || ProposalCrmAttachmentV3032::scheduled($publicationId)) {
                        $message = trim($message.' '.app(ProposalCrmAttachmentV3032::class)->attempt($actor, $proposal, $publicationId, $dealId));
                    }
                } catch (Throwable) {
                    $message .= ' PDF original preservado. Anexo HubSpot pendente; use Verificar PDF.';
                }
            }

            return $message;
        } catch (Throwable $e) {
            // Never expose raw HTTP payloads, credentials, or stack traces.
            $message = $e instanceof RuntimeException && ! ($e instanceof QueryException)
                ? mb_substr($e->getMessage(), 0, 650) : 'Falha ao comunicar ou registrar a publicação. Confira o status e tente verificar novamente.';
            if ($publication !== null) {
                try {
                    if ($alreadyComplete) {
                        // Keep the completed item journal; a value discrepancy is not a reason to recreate lines.
                        DB::table(self::PUBLICATIONS)->where('id', $publication->id)->where('state', 'complete')->update(['error' => $message, 'updated_at' => now()]);
                    } else {
                        DB::table(self::PUBLICATIONS)->where('id', $publication->id)->where('state', '!=', 'complete')->update(['state' => 'pending', 'error' => $message, 'updated_at' => now()]);
                    }
                } catch (Throwable) {
                    // The step's durable sending flag remains the protection against duplicate creates.
                }
            }

            return 'PDF emitido e preservado. HubSpot pendente: '.$message;
        } finally {
            $lock->release();
        }
    }

    /** @param array<array-key, mixed> $items */
    private function syncDealAmountV3031(EcProposal $proposal, string $companyId, string $dealId, array $items, bool $hadPublication): void
    {
        $fresh = $proposal->fresh();
        if ($fresh === null || ! $this->eligible($fresh) || ProposalCrmDecisionV309::detail((int) $fresh->id)['mode'] === 'none') {
            throw new RuntimeException('Proposta mudou durante a publicação. Valor preservado.');
        }
        $monthly = $fresh->getAttribute('monthly_final');
        $once = $fresh->getAttribute('one_time_final');
        $expected = ProposalCrmPlanV3027::dealAmountV3031($items, $monthly, $once);
        // Known V30.31 amount = one monthly charge plus the one-time charges.
        $legacy = $hadPublication ? ProposalCrmPlanV3027::money(ProposalCrmPlanV3027::cents($monthly) + ProposalCrmPlanV3027::cents($once)) : null;
        $localDeal = HubSpotDeal::query()->where('hubspot_id', $dealId)->first();
        $company = $fresh->hubspot_company_id ? HubSpotCompany::query()->find($fresh->hubspot_company_id) : null;
        if ($localDeal === null || (int) $fresh->hubspot_deal_id !== (int) $localDeal->id || $this->remoteId($company?->getAttribute('hubspot_id')) !== $companyId) {
            throw new RuntimeException('Vínculo do negócio mudou. Valor preservado.');
        }
        if (DB::table(self::PUBLICATIONS)->where('deal_external_id', $dealId)->where('proposal_id', '!=', $fresh->id)->exists()
            || EcProposal::query()->where('hubspot_deal_id', $localDeal->id)->where('id', '!=', $fresh->id)->whereNull('parent_id')->whereNotIn('status', ['draft', 'generation_failed'])->exists()) {
            throw new RuntimeException('Negócio compartilhado por outras propostas. Valor preservado.');
        }
        $this->verifyCompany($dealId, $companyId);
        $remote = $this->readDeal($dealId);
        $this->verifyOpenBrl($remote);
        $action = ProposalCrmPlanV3027::amountActionV3031($remote['properties']['amount'] ?? null, $expected, $legacy);
        if (in_array($action, ['fill', 'upgrade'], true)) {
            try {
                $response = $this->client()->patch($this->url('/crm/v3/objects/deals/'.rawurlencode($dealId)), ['properties' => ['amount' => $expected]]);
            } catch (Throwable) {
                throw new RuntimeException('Resposta da atualização do valor não confirmada. Verifique novamente; nenhum item será recriado.');
            }
            if (! $response->successful()) {
                throw new RuntimeException('Valor do negócio não confirmado (HTTP '.$response->status().'). Confira crm.objects.deals.write e tente verificar novamente.');
            }
            $remote = $this->readDeal($dealId);
            $this->verifyOpenBrl($remote);
        }
        if (ProposalCrmPlanV3027::amountActionV3031($remote['properties']['amount'] ?? null, $expected, $legacy) !== 'keep') {
            throw new RuntimeException('Valor do negócio ainda não confirmado pelo HubSpot.');
        }
        // Update only the confirmed amount in the local mirror; do not touch stage, owner or dates.
        HubSpotDeal::query()->where('id', $localDeal->id)->update(['amount' => $expected]);
    }

    /** A CRM stage sync is independent of the line-item write permission. */
    public function syncSent(User $actor, EcProposal $proposal): string
    {
        abort_unless($actor->isCommercialManager(), 403);
        if (! $this->eligible($proposal) || $proposal->status !== 'sent') {
            return '';
        }
        if (! config('proposal_crm_v3027.enabled')) {
            return 'Etapa HubSpot pendente: publicação desativada.';
        }
        $lock = Cache::lock('ec-proposal-crm-v3027:'.$proposal->id, 600);
        if (! $lock->get()) {
            return 'Etapa HubSpot pendente: publicação em andamento.';
        }
        try {
            $proposal = $proposal->fresh() ?? $proposal;
            if (! $this->eligible($proposal) || $proposal->status !== 'sent') {
                return '';
            }
            $pub = DB::table(self::PUBLICATIONS)->where('proposal_id', $proposal->id)->first();
            $dealId = $this->remoteId($pub?->deal_external_id);
            if ($dealId === null || $pub === null) {
                return 'Etapa HubSpot pendente: primeiro confirme o negócio em Verificar / continuar publicação.';
            }
            if (ProposalCrmDecisionV309::detail((int) $proposal->id)['mode'] === 'none') {
                throw new RuntimeException('Ausência de negócio confirmada pelo gestor. Etapa preservada.');
            }
            $company = $proposal->hubspot_company_id ? HubSpotCompany::query()->find($proposal->hubspot_company_id) : null;
            $companyId = $this->remoteId($company?->getAttribute('hubspot_id'));
            if ($company === null || $companyId === null || (string) $pub->company_external_id !== $companyId) {
                throw new RuntimeException('Empresa da publicação diverge do vínculo atual.');
            }
            $linked = $proposal->hubspot_deal_id ? HubSpotDeal::query()->find($proposal->hubspot_deal_id) : null;
            if ($proposal->hubspot_deal_id && $this->remoteId($linked?->getAttribute('hubspot_id')) !== $dealId) {
                throw new RuntimeException('Negócio vinculado mudou. Nenhuma etapa foi alterada.');
            }
            if (DB::table(self::PUBLICATIONS)->where('deal_external_id', $dealId)->where('proposal_id', '!=', $proposal->id)->exists()) {
                throw new RuntimeException('Negócio compartilhado por publicações distintas; confira manualmente.');
            }
            $existing = HubSpotDeal::query()->where('hubspot_id', $dealId)->first();
            if ($existing !== null && EcProposal::query()->where('hubspot_deal_id', $existing->id)->where('id', '!=', $proposal->id)->whereNull('parent_id')->whereNotIn('status', ['draft', 'generation_failed'])->exists()) {
                throw new RuntimeException('Negócio vinculado a outra proposta original. Etapa preservada.');
            }
            $remote = $this->readDeal($dealId);
            $this->verifyCompany($dealId, $companyId);
            $this->verifyOpenBrl($remote);
            $props = (array) ($remote['properties'] ?? []);
            $pipeline = (string) ($props['pipeline'] ?? '');
            $current = (string) ($props['dealstage'] ?? '');
            if ($pipeline === '' || $current === '') {
                throw new RuntimeException('Pipeline ou etapa atual não identificada.');
            }
            $stages = $this->read('/crm/v3/pipelines/deals/'.rawurlencode($pipeline).'/stages');
            $target = ProposalSentStageV3029::resolve($stages, $current, trim((string) config('proposal_crm_v3027.sent_stage', '')));
            // Confirm the local link before any remote stage write, including recovery of V30.28 partial publications.
            $this->recordLink($actor, $proposal, $company, $dealId, $remote);
            if ($target['action'] === 'advance') {
                // A fresh read avoids overwriting a stage changed since initial verification.
                $latest = $this->readDeal($dealId);
                $this->verifyOpenBrl($latest);
                if (($latest['properties']['pipeline'] ?? null) !== $pipeline || ($latest['properties']['dealstage'] ?? null) !== $current || EcProposal::query()->whereKey($proposal->id)->value('status') !== 'sent') {
                    throw new RuntimeException('Situação mudou durante a conferência; verifique novamente.');
                }
                $response = $this->client()->patch($this->url('/crm/v3/objects/deals/'.rawurlencode($dealId)), ['properties' => ['dealstage' => $target['id']]]);
                if (! $response->successful()) {
                    throw new RuntimeException('Atualização da etapa recusada pelo HubSpot (HTTP '.$response->status().'). Confira crm.objects.deals.write.');
                }
            }
            $confirmed = $this->readDeal($dealId);
            $this->verifyOpenBrl($confirmed);
            if (($confirmed['properties']['pipeline'] ?? null) !== $pipeline || ($confirmed['properties']['dealstage'] ?? null) !== $target['id']) {
                throw new RuntimeException('Etapa remota ainda não confirmada. Use a verificação, sem reemitir a proposta.');
            }
            $stageLocal = DB::table('hubspot_pipeline_stages')->where('pipeline_id', $pipeline)->where('stage_id', $target['id'])->value('id');
            HubSpotDeal::query()->where('hubspot_id', $dealId)->update(['stage_id' => $target['id'], 'stage_label' => $target['label'], 'hubspot_pipeline_stage_id' => $stageLocal]);
            $message = $target['action'] === 'preserve' ? 'Negócio já está em etapa posterior; preservada: '.$target['label'].'.' : 'Etapa HubSpot confirmada: '.$target['label'].'.';
            app(ProposalWorkflow::class)->event($proposal, $actor, 'proposal_sent_stage_v3029', ['deal_external_id' => $dealId, 'stage' => $target['id'], 'label' => $target['label'], 'action' => $target['action']]);

            return $message;
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException && ! ($e instanceof QueryException) ? mb_substr($e->getMessage(), 0, 500) : 'Não foi possível confirmar a alteração no HubSpot. Verifique novamente.';

            return 'Andamento local preservado. Etapa HubSpot pendente: '.$message;
        } finally {
            $lock->release();
        }
    }

    /** @param array<string,mixed> $plan */
    private function initialize(EcProposal $proposal, string $companyId, ?string $selectedId, array $plan): stdClass
    {
        return DB::transaction(function () use ($proposal, $companyId, $selectedId, $plan): stdClass {
            EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table(self::PUBLICATIONS)->where('proposal_id', $proposal->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            $id = DB::table(self::PUBLICATIONS)->insertGetId([
                'proposal_id' => $proposal->id, 'company_external_id' => $companyId,
                'selected_deal_external_id' => $selectedId, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $keys = array_keys((array) $plan['items']);
            if ($selectedId === null) {
                array_unshift($keys, 'deal');
            }
            foreach ($keys as $key) {
                DB::table(self::STEPS)->insert(['publication_id' => $id, 'step' => $key, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            }

            if (ProposalCrmAttachmentV3032::enabled() && ProposalCrmAttachmentV3032::individual($proposal)) {
                ProposalCrmAttachmentV3032::initialize((int) $id);
            }

            return DB::table(self::PUBLICATIONS)->where('id', $id)->firstOrFail();
        });
    }

    /** @param array<string,mixed> $plan */
    private function createDeal(stdClass $pub, string $companyId, array $plan, User $actor): string
    {
        $step = $this->step($pub, 'deal');
        if ($step->remote_id !== null) {
            return (string) $step->remote_id;
        }
        // Search is read-only despite POST. Never blindly retry an ambiguous create.
        $matches = $this->searchDeal((string) $plan['name'], (string) $plan['description']);
        if (count($matches) > 1) {
            throw new RuntimeException('Mais de um negócio com a referência desta proposta. Conferência manual necessária.');
        }
        if (count($matches) === 1) {
            $id = $matches[0];
            $this->verifyCompany($id, $companyId);
            $this->finishStep($step, $id);

            return $id;
        }
        if ($step->state === 'sending') {
            throw new RuntimeException('Criação do negócio sem resposta conclusiva. Verifique no HubSpot; a publicação não repetirá a criação sem confirmação.');
        }
        $pipeline = (string) (config('proposal_crm_v3027.pipeline') ?: config('services.hubspot.lead_pipeline', 'default'));
        $stage = (string) (config('proposal_crm_v3027.stage') ?: config('services.hubspot.lead_initial_stage', 'appointmentscheduled'));
        $stageData = $this->read('/crm/v3/pipelines/deals/'.rawurlencode($pipeline).'/stages/'.rawurlencode($stage));
        if (($stageData['id'] ?? null) !== $stage || ! in_array($stageData['metadata']['isClosed'] ?? null, [false, 'false'], true) || in_array($stage, ['contractsent', 'closedwon', 'closedlost', '14249606', '14249607'], true)) {
            throw new RuntimeException('Etapa de negócio inexistente ou não confirmada como aberta. Configure HUBSPOT_PROPOSAL_PIPELINE e HUBSPOT_PROPOSAL_STAGE.');
        }
        $props = ['dealname' => (string) $plan['name'], 'description' => (string) $plan['description'], 'pipeline' => $pipeline, 'dealstage' => $stage, 'deal_currency_code' => 'BRL'];
        // Responsible is the original creator when a verified HubSpot owner ID is available.
        // Do not assign a random owner or fabricate a closing date / contract amount.
        $proposal = EcProposal::query()->findOrFail((int) $pub->proposal_id);
        $creator = $proposal->created_by ? User::query()->find($proposal->created_by) : $actor;
        $owner = $this->remoteId($creator?->getAttribute('hubspot_owner_id'));
        if ($owner !== null) {
            $props['hubspot_owner_id'] = $owner;
        }
        $this->read('/crm/v3/objects/companies/'.rawurlencode($companyId).'?properties=name');

        return $this->create($step, 'deals', ['properties' => $props, 'associations' => [$this->association($companyId, 5)]]);
    }

    /** @return list<string> */
    private function searchDeal(string $name, string $description): array
    {
        $data = $this->request('POST', '/crm/v3/objects/deals/search', [
            'filterGroups' => [['filters' => [['propertyName' => 'dealname', 'operator' => 'EQ', 'value' => $name]]]],
            'properties' => ['dealname', 'description'], 'limit' => 100,
        ]);
        $results = $data['results'] ?? null;
        if (! is_array($results) || isset($data['paging']['next'])) {
            throw new RuntimeException('Pesquisa de negócios incompleta. Nenhum negócio novo será criado.');
        }
        $ids = [];
        foreach ($results as $item) {
            if (! is_array($item) || ($item['properties']['dealname'] ?? null) !== $name) {
                continue;
            }
            if (($item['properties']['description'] ?? null) !== $description) {
                throw new RuntimeException('Já existe negócio com mesmo nome, mas descrição diferente. Confira antes de criar.');
            }
            $id = $this->remoteId($item['id'] ?? null);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string,mixed> $props
     * @param  list<array<string,mixed>>  $remoteItems
     */
    private function publishLine(stdClass $pub, string $dealId, string $key, array $props, array $remoteItems): void
    {
        $step = $this->step($pub, $key);
        $matches = $this->matchingLines($remoteItems, $props);
        if (count($matches) > 1) {
            throw new RuntimeException('Item de linha duplicado no HubSpot. Não será criado novamente.');
        }
        if (count($matches) === 1) {
            if ($step->remote_id !== null && (string) $step->remote_id !== $matches[0]) {
                throw new RuntimeException('ID do item diverge do registro de publicação.');
            }
            $this->finishStep($step, $matches[0]);

            return;
        }
        if ($step->remote_id !== null || $step->state === 'sending') {
            throw new RuntimeException('Item enviado ainda não confirmado. Não repetiremos um POST de resultado desconhecido.');
        }
        $this->create($step, 'line_items', ['properties' => $props, 'associations' => [$this->association($dealId, 20)]]);
    }

    /** @param list<array<string,mixed>> $items
     * @param  array<string,mixed>  $props
     * @return list<string>
     */
    private function matchingLines(array $items, array $props): array
    {
        $matches = [];
        foreach ($items as $item) {
            $p = $item['properties'] ?? [];
            if (($p['hs_sku'] ?? null) !== $props['hs_sku']) {
                continue;
            }
            $frequency = (string) ($p['recurringbillingfrequency'] ?? '');
            if (($p['name'] ?? null) !== $props['name'] || ProposalCrmPlanV3027::cents($p['price'] ?? null) !== ProposalCrmPlanV3027::cents($props['price']) || ! in_array((string) ($p['quantity'] ?? ''), ['1', '1.0', '1.00'], true) || $frequency !== (string) ($props['recurringbillingfrequency'] ?? '') || (isset($p['amount']) && ProposalCrmPlanV3027::cents($p['amount']) !== ProposalCrmPlanV3027::cents($props['price']))) {
                throw new RuntimeException('Item existente diverge do preço, quantidade ou frequência da proposta. Não será alterado automaticamente.');
            }
            $id = $this->remoteId($item['id'] ?? null);
            if ($id !== null) {
                $matches[] = $id;
            }
        }

        return $matches;
    }

    /** @return list<array<string,mixed>> */
    private function dealItems(string $dealId): array
    {
        $data = $this->read('/crm/v4/objects/deals/'.rawurlencode($dealId).'/associations/line_items?limit=500');
        $items = [];
        foreach ($this->associations($data) as $record) {
            $id = $this->remoteId($record['toObjectId'] ?? null);
            if ($id === null) {
                throw new RuntimeException('Associação de item inválida.');
            }
            $items[] = $this->read('/crm/v3/objects/line_items/'.$id.'?properties=name,hs_sku,price,quantity,recurringbillingfrequency,amount');
        }

        return $items;
    }

    /** @return array<string,mixed> */
    private function readDeal(string $id): array
    {
        $data = $this->read('/crm/v3/objects/deals/'.rawurlencode($id).'?properties=dealname,description,pipeline,dealstage,hs_is_closed,deal_currency_code,amount');
        if ($this->remoteId($data['id'] ?? null) !== $id) {
            throw new RuntimeException('Identidade do negócio remoto divergente.');
        }

        return $data;
    }

    /** @param array<string,mixed> $data */
    private function verifyOpenBrl(array $data): void
    {
        $p = $data['properties'] ?? [];
        if (! in_array($p['hs_is_closed'] ?? null, [false, 'false'], true)) {
            throw new RuntimeException('Negócio fechado ou situação não confirmada. Não serão lançados novos itens.');
        }
        if (($p['deal_currency_code'] ?? null) !== 'BRL') {
            throw new RuntimeException('Moeda do negócio não confirmada como BRL.');
        }
    }

    private function verifyCompany(string $dealId, string $companyId): void
    {
        $data = $this->read('/crm/v4/objects/deals/'.rawurlencode($dealId).'/associations/companies?limit=500');
        $rows = $this->associations($data);
        foreach ($rows as $row) {
            if ($this->remoteId($row['toObjectId'] ?? null) !== $companyId) {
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
        throw new RuntimeException('Empresa não é a associação principal/única do negócio remoto. Vínculo recusado.');
    }

    /** @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private function associations(array $data): array
    {
        if (! is_array($data['results'] ?? null) || isset($data['paging']['next'])) {
            throw new RuntimeException('Consulta de associações incompleta. Operação interrompida por segurança.');
        }
        $rows = [];
        foreach ($data['results'] as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Associação remota inválida.');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string,mixed> $remote */
    private function recordLink(User $actor, EcProposal $proposal, HubSpotCompany $company, string $dealId, array $remote): void
    {
        DB::transaction(function () use ($actor, $proposal, $company, $dealId, $remote): void {
            $locked = EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->hubspot_company_id !== (int) $company->id || ProposalCrmDecisionV309::detail((int) $locked->id)['mode'] === 'none') {
                throw new RuntimeException('Vínculo da proposta alterado durante a publicação. Confira manualmente.');
            }
            $p = (array) ($remote['properties'] ?? []);
            $deal = HubSpotDeal::query()->firstOrCreate(['hubspot_id' => $dealId], [
                'name' => (string) ($p['dealname'] ?? ''), 'pipeline_id' => (string) ($p['pipeline'] ?? ''),
                'stage_id' => (string) ($p['dealstage'] ?? ''), 'currency' => 'BRL', 'is_closed' => false, 'is_closed_won' => false,
            ]);
            if ($locked->hubspot_deal_id && (int) $locked->hubspot_deal_id !== (int) $deal->id) {
                throw new RuntimeException('Outro negócio foi associado durante a publicação. Vínculo anterior preservado.');
            }
            // Read verified above, do not detach any other association from the mirror.
            $company->deals()->syncWithoutDetaching([$deal->id => ['is_primary' => true]]);
            app(ProposalActivityV305::class)->link($actor, $locked, $dealId, (string) $company->hubspot_id, false);
        });
    }

    private function step(stdClass $pub, string $key): stdClass
    {
        return DB::table(self::STEPS)->where('publication_id', $pub->id)->where('step', $key)->firstOrFail();
    }

    private function finishStep(stdClass $step, string $id): void
    {
        DB::table(self::STEPS)->where('id', $step->id)->update(['state' => 'complete', 'remote_id' => $id, 'error' => null, 'updated_at' => now()]);
    }

    /** @param array<string,mixed> $payload */
    private function create(stdClass $step, string $object, array $payload): string
    {
        // Commit a durable claim BEFORE any network write. No DB transaction spans the API call.
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Publicação deve ocorrer fora de transação de emissão.');
        }
        $client = $this->client();
        $url = $this->url('/crm/v3/objects/'.$object);
        $claimed = DB::table(self::STEPS)->where('id', $step->id)->whereIn('state', ['pending', 'rejected'])->update(['state' => 'sending', 'error' => null, 'updated_at' => now()]);
        if ($claimed !== 1) {
            throw new RuntimeException('Operação já enviada ou em andamento; não será duplicada.');
        }
        try {
            $response = $client->post($url, $payload);
        } catch (Throwable) {
            throw new RuntimeException('Resposta da criação perdida ou incerta. Use verificar publicação; nenhum POST será repetido automaticamente.');
        }
        if (! $response->successful()) {
            $status = $response->status();
            // Only definite rejection allows a later explicit retry. Other results remain sending.
            if (in_array($status, [400, 401, 403, 404, 422, 429], true)) {
                DB::table(self::STEPS)->where('id', $step->id)->update(['state' => 'rejected', 'error' => 'HTTP '.$status, 'updated_at' => now()]);
            }
            if ($status === 403 && $object === 'line_items') {
                throw new RuntimeException('Itens de linha recusados (HTTP 403). Habilite crm.objects.line_items.read e crm.objects.line_items.write no aplicativo HubSpot do Prospector. Depois use Verificar / continuar publicação. O negócio existente será reaproveitado.');
            }
            throw new RuntimeException('HubSpot recusou ou não confirmou '.$object.' (HTTP '.$status.'). Confira permissões, configuração e situação antes de continuar.');
        }
        $id = $this->remoteId($response->json('id'));
        if ($id === null) {
            throw new RuntimeException('Criação sem ID confirmado. Não será repetida automaticamente.');
        }
        $this->finishStep($step, $id);

        return $id;
    }

    /** @return array<string,mixed> */
    private function read(string $path): array
    {
        return $this->request('GET', $path);
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        try {
            $response = $method === 'GET' ? $this->client()->get($this->url($path)) : $this->client()->post($this->url($path), $payload);
        } catch (Throwable) {
            throw new RuntimeException('Consulta ao HubSpot indisponível. Tente verificar novamente.');
        }
        if (! $response->successful()) {
            if ($response->status() === 403 && str_contains($path, 'line_items')) {
                throw new RuntimeException('Consulta de itens de linha recusada (HTTP 403). Confira crm.objects.line_items.read e crm.objects.line_items.write no aplicativo HubSpot.');
            }
            throw new RuntimeException('Consulta ao HubSpot recusada (HTTP '.$response->status().'). Confira permissões e configuração.');
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Consulta ao HubSpot retornou dados inválidos.');
        }

        return $data;
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('services.hubspot.base_url', 'https://api.hubapi.com'), '/');
        if ($base === '') {
            throw new RuntimeException('URL HubSpot não configurada.');
        }

        return $base.$path;
    }

    private function client(): PendingRequest
    {
        $token = trim((string) config('services.hubspot.access_token'));
        if ($token === '') {
            throw new RuntimeException('Token HubSpot não configurado.');
        }

        return Http::withToken($token)->acceptJson()->asJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects' => false]);
    }

    private function remoteId(mixed $id): ?string
    {
        return (is_string($id) || is_int($id)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $id) === 1 ? (string) $id : null;
    }

    /** @return array{to:array{id:string},types:list<array{associationCategory:string,associationTypeId:int}>} */
    private function association(string $id, int $type): array
    {
        return ['to' => ['id' => $id], 'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => $type]]];
    }
}
