<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Explicit proposal-only CRM decisions; never changes the formal status or remote CRM. */
final class ProposalCrmDecisionV309
{
    public const NONE = 'proposal_no_hubspot_deal_v309';

    /** @return literal-string */
    public static function decisionSql(): string
    {
        return <<<'SQL'
            COALESCE((SELECT CASE d309.event WHEN 'proposal_no_hubspot_deal_v309' THEN 'none' ELSE 'linked' END
                FROM ec_proposal_events AS d309 WHERE d309.proposal_id = ec_proposals.id
                AND d309.event IN ('proposal_no_hubspot_deal_v309','historical_crm_link_confirmed','proposal_hubspot_link_v305')
                ORDER BY d309.id DESC LIMIT 1),
                CASE WHEN EXISTS (SELECT 1 FROM ec_proposal_history_metadata AS h309
                    WHERE h309.proposal_id = ec_proposals.id AND h309.crm_match = 'manual_confirmed')
                    THEN 'linked' ELSE 'automatic' END)
            SQL;
    }

    /**
     * Actual company/deal pair in the mirror, including secondary associations.
     *
     * @return literal-string
     */
    public static function linkedDealSql(): string
    {
        return <<<'SQL'
            (SELECT dl309.id FROM hubspot_deals AS dl309
                WHERE dl309.id = COALESCE(ec_proposals.hubspot_deal_id,
                    (SELECT hm309.crm_deal_id FROM ec_proposal_history_metadata AS hm309 WHERE hm309.proposal_id = ec_proposals.id AND hm309.crm_match = 'manual_confirmed'))
                AND EXISTS (SELECT 1 FROM hubspot_company_deal AS a309 WHERE a309.hubspot_deal_id = dl309.id
                    AND a309.hubspot_company_id = COALESCE(ec_proposals.hubspot_company_id,
                        (SELECT hc309.crm_company_id FROM ec_proposal_history_metadata AS hc309 WHERE hc309.proposal_id = ec_proposals.id AND hc309.crm_match = 'manual_confirmed'))))
            SQL;
    }

    /** @return literal-string */
    public static function linkedStateSql(): string
    {
        return '(SELECT CASE COALESCE(NULLIF(ds309.stage_id, \'\'), ds309.stage_label) '
            ."WHEN 'closedwon' THEN 'accepted' WHEN 'contractsent' THEN 'accepted' WHEN '14249606' THEN 'accepted' WHEN '14249607' THEN 'accepted' "
            ."WHEN 'Negócio fechado' THEN 'accepted' WHEN 'Aceite da proposta' THEN 'accepted' WHEN 'Contrato assinado' THEN 'accepted' WHEN 'Contrato Assinado' THEN 'accepted' WHEN 'Início do teste' THEN 'accepted' WHEN 'Inicio do teste' THEN 'accepted' "
            ."WHEN 'closedlost' THEN 'declined' WHEN 'Recusou' THEN 'declined' WHEN 'decisionmakerboughtin' THEN 'presented' WHEN 'Proposta apresentada' THEN 'presented' "
            ."WHEN '13185626' THEN 'waiting' WHEN 'Oportunidade Futura' THEN 'waiting' WHEN 'Oportunidade futura' THEN 'waiting' WHEN '13185627' THEN 'discarded' WHEN 'Descartes' THEN 'discarded' WHEN '13185628' THEN 'out_of_focus' WHEN 'Leads fora foco' THEN 'out_of_focus' ELSE NULL END "
            ."FROM hubspot_deals AS ds309 WHERE (ds309.pipeline_id = 'default' OR ds309.pipeline_id IS NULL OR ds309.pipeline_id = '') AND ds309.id = ".self::linkedDealSql().')';
    }

    public static function associated(int $companyId, int $dealId): bool
    {
        return DB::table('hubspot_company_deal')->where('hubspot_company_id', $companyId)->where('hubspot_deal_id', $dealId)->exists();
    }

    /** @param list<int> $ids
     * @return array<int,array{mode:string,external_id:?string,name:?string,stage:?string}>
     */
    public static function decisions(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('ec_proposals')->whereIn('ec_proposals.id', $ids)->select('ec_proposals.id')
            ->selectRaw(self::decisionSql().' AS mode309')->selectRaw(self::linkedDealSql().' AS local_deal309')->get();
        $deals = DB::table('hubspot_deals')->whereIn('id', $rows->pluck('local_deal309')->filter()->unique()->values()->all())
            ->get(['id', 'hubspot_id', 'name', 'stage_label'])->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $deal = $row->mode309 === 'linked' ? $deals->get($row->local_deal309) : null;
            $result[(int) $row->id] = ['mode' => (string) $row->mode309, 'external_id' => $deal ? (string) $deal->hubspot_id : null, 'name' => $deal ? (string) $deal->name : null, 'stage' => $deal ? (string) $deal->stage_label : null];
        }

        return $result;
    }

    /** @return array{mode:string,external_id:?string,name:?string,stage:?string} */
    public static function detail(int $id): array
    {
        return self::decisions([$id])[$id] ?? ['mode' => 'automatic', 'external_id' => null, 'name' => null, 'stage' => null];
    }

    /** @return list<array{company_id:string,company_name:string,deal_id:string,deal_name:string,stage:string}> */
    public static function choices(EcProposal $proposal): array
    {
        $externalIds = [];
        foreach ([ProposalCommercialStatusV30::evidence((int) $proposal->id), ProposalAttachmentAcceptanceV29::evidence((int) $proposal->id)] as $record) {
            foreach ((array) ($record['attachments'] ?? []) as $item) {
                if (is_array($item) && (is_int($item['deal_id'] ?? null) || is_string($item['deal_id'] ?? null))) {
                    $id = (string) $item['deal_id'];
                    if (preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1) {
                        $externalIds[] = $id;
                    }
                }
            }
        }
        $meta = DB::table('ec_proposal_history_metadata')->where('proposal_id', $proposal->id)->first(['crm_company_id', 'crm_deal_id']);
        $companyIds = array_values(array_filter([$proposal->hubspot_company_id, $meta?->crm_company_id]));
        $dealIds = array_values(array_filter([$proposal->hubspot_deal_id, $meta?->crm_deal_id]));
        $rows = DB::table('hubspot_company_deal as link')->join('hubspot_deals as d', 'd.id', '=', 'link.hubspot_deal_id')->join('hubspot_companies as c', 'c.id', '=', 'link.hubspot_company_id')
            ->where(function ($q) use ($companyIds, $dealIds, $externalIds): void {
                $q->whereIn('link.hubspot_company_id', $companyIds)->orWhereIn('link.hubspot_deal_id', $dealIds)->orWhereIn('d.hubspot_id', array_unique($externalIds));
            })->orderBy('d.name')->orderBy('c.name')->limit(300)->get(['d.hubspot_id as deal_external', 'd.name as deal_name', 'd.stage_label', 'c.hubspot_id as company_external', 'c.name as company_name']);
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['company_id' => (string) $row->company_external, 'company_name' => (string) $row->company_name, 'deal_id' => (string) $row->deal_external, 'deal_name' => (string) $row->deal_name, 'stage' => (string) $row->stage_label];
        }

        return $result;
    }

    public function markNone(User $actor, EcProposal $proposal): void
    {
        abort_unless($actor->isCommercialManager(), 403);
        DB::transaction(function () use ($actor, $proposal): void {
            $p = EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            abort_if($p->status === 'generating', 422);
            $meta = DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->lockForUpdate()->first();
            if (self::detail((int) $p->id)['mode'] === 'none' && $p->hubspot_deal_id === null && $meta?->crm_deal_id === null) {
                return;
            }
            // EC_CRM_VISIBILITY_V3010
            $stateBefore = ProposalCommercialStatusV30::effective((int) $p->id, (string) $p->status);
            $previous = ['deal_id' => $p->hubspot_deal_id, 'company_id' => $p->hubspot_company_id, 'metadata_deal_id' => $meta?->crm_deal_id, 'metadata_match' => $meta?->crm_match, 'metadata_stage' => $meta?->crm_stage];
            $p->forceFill(['hubspot_deal_id' => null, 'updated_by' => $actor->id])->save();
            if ($meta !== null) {
                DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->update(['crm_deal_id' => null, 'crm_match' => 'no_deal', 'crm_stage' => null, 'updated_at' => now('UTC')]);
            }
            app(ProposalWorkflow::class)->event($p, $actor, self::NONE, ['previous' => $previous, 'commercial_status_before' => $stateBefore, 'evidence' => 'Gestor informou que esta proposta não possui negócio correspondente no HubSpot.']);
            ProposalCrmVisibilityV3010::freeze($p, $stateBefore, 'manager_no_deal');
        }, 3);
    }
}
