<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use Illuminate\Support\Facades\DB;

/** Independent commercial classification while a manager has confirmed there is no CRM deal. */
final class ProposalCrmVisibilityV3010
{
    public const PREFIX = 'proposal_crm_frozen_v3010_';

    public const STATES = ['accepted', 'declined', 'presented', 'waiting', 'discarded', 'out_of_focus'];

    /** @return literal-string */
    public static function frozenSql(): string
    {
        return <<<'SQL'
        (SELECT CASE freeze3010.event
            WHEN 'proposal_crm_frozen_v3010_accepted' THEN 'accepted'
            WHEN 'proposal_crm_frozen_v3010_declined' THEN 'declined'
            WHEN 'proposal_crm_frozen_v3010_presented' THEN 'presented'
            WHEN 'proposal_crm_frozen_v3010_waiting' THEN 'waiting'
            WHEN 'proposal_crm_frozen_v3010_discarded' THEN 'discarded'
            WHEN 'proposal_crm_frozen_v3010_out_of_focus' THEN 'out_of_focus'
            ELSE NULL END
            FROM ec_proposal_events AS freeze3010
            WHERE freeze3010.proposal_id = ec_proposals.id
            AND freeze3010.event IN ('proposal_crm_frozen_v3010_accepted','proposal_crm_frozen_v3010_declined','proposal_crm_frozen_v3010_presented','proposal_crm_frozen_v3010_waiting','proposal_crm_frozen_v3010_discarded','proposal_crm_frozen_v3010_out_of_focus','proposal_crm_frozen_v3010_unclassified')
            AND freeze3010.id > COALESCE((SELECT MAX(n3010.id) FROM ec_proposal_events AS n3010 WHERE n3010.proposal_id = ec_proposals.id AND n3010.event = 'proposal_no_hubspot_deal_v309'),0)
            ORDER BY freeze3010.id DESC LIMIT 1)
        SQL;
    }

    /** Save the state at the instant the manager removes the CRM association. Formal status is untouched. */
    public static function freeze(EcProposal $p, string $state, string $source, ?int $noneId = null): void
    {
        $state = in_array($state, self::STATES, true) ? $state : 'unclassified';
        DB::table('ec_proposal_events')->insert([
            'proposal_id' => $p->id,
            'event' => self::PREFIX.$state,
            'metadata' => json_encode(['state' => $state, 'source' => $source, 'none_event_id' => $noneId], JSON_THROW_ON_ERROR),
            'actor_id' => null,
            'created_at' => now('UTC'),
        ]);
    }

    public static function fromStage(mixed $stage): ?string
    {
        if (! is_string($stage)) {
            return null;
        }

        return ProposalCommercialStatusV30::STAGES[$stage] ?? match ($stage) {
            'Negócio fechado', 'Aceite da proposta', 'Contrato assinado', 'Contrato Assinado', 'Início do teste', 'Inicio do teste' => 'accepted',
            'Recusou' => 'declined',
            'Proposta apresentada' => 'presented',
            'Oportunidade Futura', 'Oportunidade futura' => 'waiting',
            'Descartes' => 'discarded',
            'Leads fora foco' => 'out_of_focus',
            default => null,
        };
    }

    /** Recover only decisions that still say no deal, from evidence recorded BEFORE the decision.
     *
     * @return array{recovered:int,unclassified:int,already:int,skipped:int}
     */
    public function recover(bool $apply): array
    {
        $ids = DB::table('ec_proposal_events')->where('event', ProposalCrmDecisionV309::NONE)->distinct()->pluck('proposal_id');
        $totals = ['recovered' => 0, 'unclassified' => 0, 'already' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id, $apply): string {
                $query = EcProposal::query()->whereKey((int) $id);
                $p = ($apply ? $query->lockForUpdate() : $query)->first();
                if ($p === null || ProposalCrmDecisionV309::detail((int) $id)['mode'] !== 'none') {
                    return 'skipped';
                }
                $none = DB::table('ec_proposal_events')->where('proposal_id', $id)->where('event', ProposalCrmDecisionV309::NONE)->latest('id')->first(['id', 'metadata']);
                if ($none === null) {
                    return 'skipped';
                }
                if (DB::table('ec_proposal_events')->where('proposal_id', $id)->where('id', '>', $none->id)->whereIn('event', array_map(static fn (string $state): string => self::PREFIX.$state, [...self::STATES, 'unclassified']))->exists()) {
                    return 'already';
                }
                $record = json_decode((string) $none->metadata, true);
                $previous = is_array($record) && is_array($record['previous'] ?? null) ? $record['previous'] : [];
                $prior = DB::table('ec_proposal_events')->where('proposal_id', $id)->where('id', '<', $none->id)->whereIn('event', ['historical_crm_link_confirmed', ProposalActivityV305::LINK_EVENT, ProposalCrmDecisionV309::NONE])->latest('id')->first(['event', 'metadata']);
                $state = null;
                $source = 'legacy_no_deal_without_proven_state';
                if (is_array($record) && is_string($record['commercial_status_before'] ?? null)) {
                    $candidate = $record['commercial_status_before'];
                    $state = in_array($candidate, self::STATES, true) ? $candidate : null;
                    $source = 'saved_previous_state';
                } elseif (($prior !== null && $prior->event !== ProposalCrmDecisionV309::NONE) || ($previous['metadata_match'] ?? null) === 'manual_confirmed') {
                    $link = $prior !== null ? json_decode((string) $prior->metadata, true) : null;
                    $state = self::fromStage($previous['metadata_stage'] ?? (is_array($link) ? ($link['stage'] ?? null) : null));
                    $source = 'legacy_recorded_link_stage';
                } elseif ($prior === null) {
                    $auto = DB::table('ec_proposal_events')->where('proposal_id', $id)->where('id', '<', $none->id)->whereIn('event', ProposalCommercialStatusV30::events())->latest('id')->value('event');
                    if (is_string($auto)) {
                        $candidate = substr($auto, strlen(ProposalCommercialStatusV30::PREFIX));
                        $state = in_array($candidate, self::STATES, true) ? $candidate : null;
                        $source = 'legacy_attachment_status_before_no_deal';
                    } elseif (DB::table('ec_proposal_events')->where('proposal_id', $id)->where('id', '<', $none->id)->where('event', ProposalAttachmentAcceptanceV29::EVENT)->exists()) {
                        $state = 'accepted';
                        $source = 'legacy_attachment_v29_before_no_deal';
                    }
                }
                if ($apply) {
                    self::freeze($p, $state ?? '', $source, (int) $none->id);
                }

                return $state !== null ? 'recovered' : 'unclassified';
            }, 3);
            if (array_key_exists($result, $totals)) {
                $totals[$result]++;
            }
        }

        return $totals;
    }
}
