<?php

// EC_CRM_LABEL_V3011
// EC_CRM_CONFIRMATION_V3012
// EC_EXCLUSIVE_NO_HUBSPOT_V3014

namespace App\Services\Proposals;

use App\Models\EcProposal;
use Illuminate\Support\Facades\DB;

/** A matching attachment is evidence, not the manager's confirmation of a company/deal pair. */
final class ProposalCrmLinkLabelV3011
{
    public const LABELS = [
        'linked' => 'Vinculada ao HubSpot',
        'unlinked' => 'Não vinculada',
        'pending' => 'Aguardando vínculo',
        'none' => 'Sem negócio no HubSpot',
    ];

    public const HINTS = [
        'linked' => 'Empresa e negócio confirmados pelo gestor e associados no espelho local.',
        'unlinked' => 'Nenhum vínculo ou candidato identificado. A ausência de negócio ainda não foi confirmada.',
        'pending' => 'Há empresa, anexo, negócio sugerido ou vínculo a conferir. Confirme a empresa e o negócio nos detalhes.',
        'none' => 'Ausência de negócio confirmada pelo gestor. Categoria exclusiva na listagem; histórico preservado.',
    ];

    /** @return 'linked'|'unlinked'|'pending'|'none' */
    public static function state(string $decision, bool $hasConfirmedPair, bool $hasCandidate): string
    {
        return match (true) {
            $decision === 'none' => 'none',
            $decision === 'linked' && $hasConfirmedPair => 'linked',
            $decision === 'linked' || $hasCandidate || $hasConfirmedPair => 'pending',
            default => 'unlinked',
        };
    }

    /**
     * Resolve one shared, read-only projection for both listing and detail. Do not use URL availability as proof.
     *
     * @param  iterable<int, EcProposal>  $proposals
     * @return array<int,array{mode:string,external_id:?string,name:?string,stage:?string,state:string}>
     */
    public static function contexts(iterable $proposals): array
    {
        $ids = [];
        $candidates = [];
        foreach ($proposals as $proposal) {
            $id = (int) $proposal->id;
            $ids[] = $id;
            $candidates[$id] = $proposal->hubspot_company_id !== null || $proposal->hubspot_deal_id !== null;
        }
        if ($ids === []) {
            return [];
        }
        foreach (DB::table('ec_proposal_history_metadata')->whereIn('proposal_id', $ids)->get(['proposal_id', 'crm_company_id', 'crm_deal_id', 'evidence']) as $row) {
            $id = (int) $row->proposal_id;
            $evidence = json_decode((string) $row->evidence, true);
            $crm = is_array($evidence) && is_array($evidence['crm_v4'] ?? null) ? $evidence['crm_v4'] : [];
            if ($row->crm_company_id !== null || $row->crm_deal_id !== null || ! empty($crm['company_candidates']) || ! empty($crm['deal_candidates']) || ! empty($crm['generic_candidate'])) {
                $candidates[$id] = true;
            }
        }
        // A pending V30 event supersedes older V29 evidence, but its candidates may still need confirmation.
        $seen = [];
        foreach ([ProposalCommercialStatusV30::events(), [ProposalAttachmentAcceptanceV29::EVENT]] as $events) {
            $latest = DB::table('ec_proposal_events')->whereIn('proposal_id', $ids)->whereIn('event', $events)->selectRaw('MAX(id) AS id')->groupBy('proposal_id');
            foreach (DB::table('ec_proposal_events')->whereIn('id', $latest)->get(['proposal_id', 'metadata']) as $row) {
                $id = (int) $row->proposal_id;
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $record = json_decode((string) $row->metadata, true);
                if (! is_array($record) || ! is_array($record['attachments'] ?? null)) {
                    continue;
                }
                foreach ($record['attachments'] as $attachment) {
                    $external = is_array($attachment) ? ($attachment['deal_id'] ?? null) : null;
                    if ((is_string($external) || is_int($external)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $external) === 1) {
                        $candidates[$id] = true;
                        break;
                    }
                }
            }
        }
        $decisions = ProposalCrmDecisionV309::decisions($ids);
        $result = [];
        foreach ($ids as $id) {
            $decision = $decisions[$id] ?? self::emptyDecision();
            $confirmedPair = $decision['external_id'] !== null && preg_match('/^[1-9][0-9]{0,19}$/D', $decision['external_id']) === 1;
            $result[$id] = $decision + ['state' => self::state($decision['mode'], $confirmedPair, $candidates[$id])];
        }

        return $result;
    }

    /** @return array{mode:string,external_id:?string,name:?string,stage:?string,state:string} */
    public static function context(EcProposal $proposal): array
    {
        return self::contexts([$proposal])[(int) $proposal->id] ?? self::emptyDecision() + ['state' => 'unlinked'];
    }

    /** @return array{mode:string,external_id:?string,name:?string,stage:?string} */
    private static function emptyDecision(): array
    {
        return ['mode' => 'automatic', 'external_id' => null, 'name' => null, 'stage' => null];
    }
}
