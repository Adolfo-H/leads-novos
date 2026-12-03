<?php

namespace App\Services\Proposals;

use Illuminate\Support\Facades\DB;

/**
 * EC_PROPOSAL_PERFORMANCE_V3020: one aggregate for all proposal indicators.
 * The existing revision, archive, CRM and individual decision rules are the
 * single source of truth. No persistent cache or denormalized commercial state.
 */
final class ProposalListPerformanceV3020
{
    /** @return literal-string */
    public static function categorySql(): string
    {
        return '(CASE WHEN '.ProposalListActionsV308::archivedSql()." THEN 'archived' ELSE ".ProposalCommercialStatusV30::displaySql().' END)';
    }

    /** @return array<string, int> */
    public static function counts(bool $historical): array
    {
        // history metadata has proposal_id as primary key. The old LEFT JOIN
        // is unnecessary here: all business-state subqueries reference proposals.
        $states = DB::table('ec_proposals')
            ->whereRaw(ProposalRevisionListV304::currentSql())
            ->selectRaw(self::categorySql().' AS proposal_state');

        $rows = DB::query()->fromSub($states, 'proposal_states')
            ->select('proposal_state')
            ->selectRaw('COUNT(*) AS qty')
            ->groupBy('proposal_state')->get();

        $counts = array_fill_keys([
            'total', 'archived', ...($historical ? ['draft', 'sent'] : ['issued', 'draft']),
            'accepted', 'declined', 'presented', 'waiting', 'discarded', 'out_of_focus',
            'partially_accepted', 'no_hubspot',
        ], 0);
        $issuedKey = $historical ? 'sent' : 'issued';

        foreach ($rows as $row) {
            $state = (string) $row->proposal_state;
            $qty = (int) $row->qty;
            if ($state === 'archived') {
                $counts['archived'] += $qty;

                continue;
            }
            $counts['total'] += $qty;
            // Preserve both legacy keys: the manager view calls this group
            // 'sent', the native view calls it 'issued'.
            if (in_array($state, ['imported', 'issued', 'sent'], true)) {
                $counts[$issuedKey] = ($counts[$issuedKey] ?? 0) + $qty;
            } elseif ($state !== 'total' && array_key_exists($state, $counts)) {
                $counts[$state] += $qty;
            }
        }

        return $counts;
    }
}
