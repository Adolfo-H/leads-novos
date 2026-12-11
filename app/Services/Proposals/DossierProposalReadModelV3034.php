<?php

namespace App\Services\Proposals;

use App\Models\Company;
use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Read-only projection of confirmed company/deal/proposal pairs, never inferred from names. */
final class DossierProposalReadModelV3034
{
    /**
     * @param  list<int>  $dealIds
     * @return array<int, list<EcProposal>>
     */
    public function forDeals(Company $company, User $actor, array $dealIds): array
    {
        if ((! $actor->isCommercialManager() && ! $actor->isCommercialSeller()) || ! $actor->hasVerifiedEmail() || Gate::forUser($actor)->denies('view', $company) || $dealIds === []) {
            return [];
        }

        // The Company relation already applies the trusted fiscal link policy.
        $companyIds = $company->hubSpotCompanies()->pluck('hubspot_companies.id')->all();
        if ($companyIds === []) {
            return [];
        }

        $rows = EcProposal::query()
            ->leftJoin('ec_proposal_history_metadata as hist', 'hist.proposal_id', '=', 'ec_proposals.id')
            ->join('hubspot_company_deal as pair3034', static function (JoinClause $join): void {
                $join->on('pair3034.hubspot_company_id', '=', DB::raw("COALESCE(ec_proposals.hubspot_company_id, CASE WHEN hist.crm_match = 'manual_confirmed' THEN hist.crm_company_id END)"))
                    ->on('pair3034.hubspot_deal_id', '=', DB::raw("COALESCE(ec_proposals.hubspot_deal_id, CASE WHEN hist.crm_match = 'manual_confirmed' THEN hist.crm_deal_id END)"));
            })
            ->whereIn('pair3034.hubspot_company_id', $companyIds)
            ->whereIn('pair3034.hubspot_deal_id', $dealIds)
            // Same commercial membership as HubSpotCompany::commercialDeals().
            ->where(static function ($query): void {
                $query->where('pair3034.is_primary', true)
                    ->orWhereRaw('(SELECT COUNT(*) FROM hubspot_company_deal AS count3034 WHERE count3034.hubspot_deal_id = pair3034.hubspot_deal_id) = 1');
            })
            ->whereRaw(ProposalCrmDecisionV309::decisionSql()." = 'linked'")
            ->whereRaw(ProposalRevisionListV304::currentSql())
            ->whereRaw(ProposalListActionsV308::activeSql())
            ->select('ec_proposals.*', 'pair3034.hubspot_deal_id as dossier_deal_id_v3034')
            ->selectRaw(ProposalCommercialStatusV30::displaySql().' AS hist_effective_status')
            ->selectRaw(ProposalCrmDecisionV309::decisionSql().' AS crm_decision_v309')
            ->selectRaw(ProposalRevisionListV304::pendingSql())
            ->addSelect([
                'hist.title as hist_title', 'hist.document_name as hist_document_name', 'hist.historic_year as hist_year',
                'hist.historic_number as hist_number', 'hist.issued_on as hist_issued_on', 'hist.responsible_name as hist_responsible_name',
                'hist.responsible_email as hist_responsible_email', 'hist.monthly_amount as hist_monthly_amount', 'hist.one_time_amount as hist_one_time_amount',
                'hist.services as hist_services', 'hist.commercial_status as hist_commercial_status', 'hist.evidence as dossier_evidence_v3034',
                'hist.document_sha256 as dossier_document_sha256_v1',
            ])
            ->with(['documents' => static fn ($query) => $query->whereIn('kind', ['proposal_pdf', 'consolidated_pdf', 'historical_pdf', 'historical_original'])->orderBy('id')])
            ->orderByDesc('ec_proposals.issued_on')
            ->orderByDesc('ec_proposals.id')
            ->get();

        $result = [];
        foreach ($rows as $proposal) {
            $result[(int) $proposal->getAttribute('dossier_deal_id_v3034')][] = $proposal;
        }

        return $result;
    }
}
