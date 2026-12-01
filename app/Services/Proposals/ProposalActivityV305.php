<?php

// EC_PROPOSAL_ACTIVITY_V305

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\HubSpotDealCompanyAssociationService;
use App\Services\HubSpotWebhookMirrorSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

final class ProposalActivityV305
{
    public const LINK_EVENT = 'proposal_hubspot_link_v305';

    public const MANUAL_EVENTS = [
        'status_sent' => 'Enviada ao cliente',
        'status_accepted' => 'Aceite registrado',
        'status_partially_accepted' => 'Aceite parcial registrado',
        'status_declined' => 'Recusa registrada',
        self::LINK_EVENT => 'Negócio vinculado',
        ProposalCrmDecisionV309::NONE => 'Sem negócio no HubSpot',
    ];

    private static function commercialLinks(): Builder
    {
        return DB::table('hubspot_company_deal as link')
            ->join('hubspot_deals as deal', 'deal.id', '=', 'link.hubspot_deal_id')
            ->whereRaw('( (SELECT COUNT(*) FROM hubspot_company_deal AS all_links WHERE all_links.hubspot_deal_id = link.hubspot_deal_id) = 1 OR (link.is_primary = TRUE AND (SELECT COUNT(*) FROM hubspot_company_deal AS prim WHERE prim.hubspot_deal_id = link.hubspot_deal_id AND prim.is_primary = TRUE) = 1) )');
    }

    /** @return Collection<int, stdClass> */
    public static function deals(int $companyId): Collection
    {
        return self::commercialLinks()->where('link.hubspot_company_id', $companyId)
            ->orderByDesc('deal.id')->limit(200)
            ->get(['deal.hubspot_id', 'deal.name', 'deal.stage_label']);
    }

    /** Only an ID or a HubSpot deal URL in the configured portal; never fetch the supplied URL. */
    public static function dealId(string $input, string $portal): ?string
    {
        $input = trim($input);
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $input) === 1) {
            return $input;
        }
        if (preg_match('~^https://app\.hubspot\.com/contacts/([1-9][0-9]{0,19})/record/0-3/([1-9][0-9]{0,19})(?:/)?(?:\?[^#\s]*)?(?:#[^\s]*)?$~D', $input, $parts) === 1 && $portal !== '' && $parts[1] === $portal) {
            return $parts[2];
        }

        return null;
    }

    /** Commercial company is the sole association or the one unambiguous primary. */
    public static function belongs(int $companyId, int $dealId): bool
    {
        return self::commercialLinks()->where('link.hubspot_company_id', $companyId)
            ->where('link.hubspot_deal_id', $dealId)->exists();
    }

    /**
     * Link only the chosen version, and never rewrite another version's association or formal state.
     * A missing deal from an explicit ID can be read into the existing local CRM mirror.
     */
    // EC_CRM_DECISION_V309: secondary associations only on explicit manager confirmation.
    public function link(User $actor, EcProposal $proposal, string $dealId, ?string $companyExternalId, bool $lookup, bool $allowSecondary = false): void
    {
        abort_unless($actor->isCommercialManager(), 403);
        abort_if($proposal->origin === 'imported' || $proposal->status === 'generating', 422);
        $company = $proposal->hubspot_company_id ? HubSpotCompany::query()->find($proposal->hubspot_company_id) : null;
        if ($company === null && $companyExternalId !== null) {
            $company = HubSpotCompany::query()->where('hubspot_id', $companyExternalId)->first();
        }
        if ($company === null) {
            throw ValidationException::withMessages(['company_external_id' => 'Vincule a empresa do HubSpot primeiro ou informe seu ID externo válido no espelho local.']);
        }
        $companyId = (int) $company->getKey();
        $deal = HubSpotDeal::query()->where('hubspot_id', $dealId)->first();
        // Read only the requested record or its associations if the explicit lookup needs a refresh.
        if ($lookup) {
            try {
                if ($deal === null) {
                    app(HubSpotWebhookMirrorSyncService::class)->refreshDealForProposalV305($dealId);
                    $deal = HubSpotDeal::query()->where('hubspot_id', $dealId)->first();
                } elseif (! self::belongs($companyId, (int) $deal->getKey()) && ! ($allowSecondary && ProposalCrmDecisionV309::associated($companyId, (int) $deal->getKey()))) {
                    app(HubSpotDealCompanyAssociationService::class)->syncForDeal($deal);
                }
            } catch (Throwable) {
                throw ValidationException::withMessages(['deal_lookup' => 'Não foi possível sincronizar esse negócio do HubSpot. Confira o ID e tente novamente. Nenhum vínculo da proposta foi alterado.']);
            }
        }
        if ($deal === null) {
            throw ValidationException::withMessages(['deal_lookup' => 'Negócio não encontrado. Confira o ID externo ou use a busca pelo ID/link após sincronizar o HubSpot.']);
        }
        $localDealId = (int) $deal->getKey();
        DB::transaction(function () use ($actor, $proposal, $company, $companyId, $deal, $localDealId, $dealId, $allowSecondary): void {
            $locked = EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->origin === 'imported' || $locked->status === 'generating', 422);
            if ($locked->hubspot_company_id !== null && (int) $locked->hubspot_company_id !== $companyId) {
                throw ValidationException::withMessages(['company_external_id' => 'A empresa vinculada à proposta mudou. Reabra a tela e confira.']);
            }
            if (! self::belongs($companyId, $localDealId) && ! ($allowSecondary && ProposalCrmDecisionV309::associated($companyId, $localDealId))) {
                throw ValidationException::withMessages(['deal_lookup' => 'Confira a empresa associada ao negócio. Para uma associação secundária real, confirme a opção específica de vínculo.']);
            }
            if ((int) $locked->hubspot_company_id === $companyId && (int) $locked->hubspot_deal_id === $localDealId && ProposalCrmDecisionV309::detail((int) $locked->id)['mode'] === 'linked') {
                return;
            }
            $previous = ['company_id' => $locked->hubspot_company_id, 'deal_id' => $locked->hubspot_deal_id];
            $locked->forceFill(['hubspot_company_id' => $companyId, 'hubspot_deal_id' => $localDealId, 'updated_by' => $actor->id])->save();
            app(ProposalWorkflow::class)->event($locked, $actor, self::LINK_EVENT, [
                'previous' => $previous, 'company_id' => $companyId, 'company_name' => $company->name,
                'deal_id' => $localDealId, 'deal_external_id' => $dealId, 'deal_name' => $deal->name, 'stage' => $deal->stage_label,
            ]);
        }, 3);
    }

    /**
     * @param  list<int>  $versionIds
     * @return list<array{version_id:int,version:string,label:string,when:string,actor:string,evidence:?string,services:list<string>,deal:?string,deal_id:?string}>
     */
    public static function history(array $versionIds): array
    {
        $rows = DB::table('ec_proposal_events as e')
            ->join('ec_proposals as p', 'p.id', '=', 'e.proposal_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->whereIn('e.proposal_id', $versionIds)->whereIn('e.event', array_keys(self::MANUAL_EVENTS))
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->get(['e.proposal_id', 'e.event', 'e.created_at', 'e.actor_id', 'e.metadata', 'p.revision', 'u.name as actor_name']);
        $items = [];
        foreach ($rows as $row) {
            $meta = is_string($row->metadata) ? json_decode($row->metadata, true) : null;
            $meta = is_array($meta) ? $meta : [];
            $evidence = $meta['evidence'] ?? null;
            $dealName = $meta['deal_name'] ?? null;
            $dealId = $meta['deal_external_id'] ?? null;
            $items[] = [
                'version_id' => (int) $row->proposal_id,
                'version' => (int) $row->revision > 0 ? 'REV'.$row->revision : 'Original',
                'label' => self::MANUAL_EVENTS[(string) $row->event],
                'when' => $row->created_at ? CarbonImmutable::parse((string) $row->created_at, 'UTC')->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i') : 'Data não informada',
                'actor' => (string) ($row->actor_name ?: ($row->actor_id ? 'Usuário #'.$row->actor_id : 'Sistema')),
                'evidence' => is_string($evidence) && trim($evidence) !== '' ? $evidence : null,
                'services' => HistoricalProposalReadModel::labels($meta['accepted_services'] ?? []),
                'deal' => $row->event === self::LINK_EVENT && is_string($dealName) ? $dealName : null,
                'deal_id' => $row->event === self::LINK_EVENT && is_string($dealId) ? $dealId : null,
            ];
        }

        return $items;
    }
}
