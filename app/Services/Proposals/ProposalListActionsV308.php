<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ProposalListActionsV308
{
    public const ARCHIVE = 'proposal_list_archived_v308';

    public const RESTORE = 'proposal_list_restored_v308';

    /** @return literal-string */
    public static function archivedSql(): string
    {
        return <<<'SQL'
            (COALESCE((SELECT e308.event FROM ec_proposal_events AS e308
                WHERE e308.proposal_id = COALESCE(ec_proposals.parent_id, ec_proposals.id)
                  AND e308.event IN ('proposal_list_archived_v308','proposal_list_restored_v308')
                ORDER BY e308.id DESC LIMIT 1), '') = 'proposal_list_archived_v308')
            SQL;
    }

    /** @return literal-string */
    public static function activeSql(): string
    {
        return 'NOT '.self::archivedSql();
    }

    public static function archived(EcProposal $proposal): bool
    {
        return DB::table('ec_proposal_events')->where('proposal_id', (int) ($proposal->parent_id ?: $proposal->id))
            ->whereIn('event', [self::ARCHIVE, self::RESTORE])->orderByDesc('id')->value('event') === self::ARCHIVE;
    }

    /** Visibility is independent of formal status, prices, documents and CRM evidence. */
    public function setArchived(User $actor, EcProposal $proposal, bool $archive): void
    {
        abort_unless($actor->isCommercialManager(), 403);
        DB::transaction(function () use ($actor, $proposal, $archive): void {
            $rootId = (int) ($proposal->parent_id ?: $proposal->id);
            $root = EcProposal::query()->whereKey($rootId)->lockForUpdate()->firstOrFail();
            if (self::archived($root) === $archive) {
                return;
            }
            if ($archive && EcProposal::query()->where(function ($query) use ($rootId): void {
                $query->where('id', $rootId)->orWhere('parent_id', $rootId);
            })->where('status', 'generating')->exists()) {
                throw ValidationException::withMessages(['proposal' => 'A proposta está em geração. Conclua a emissão antes de arquivar.']);
            }
            DB::table('ec_proposal_events')->insert([
                'proposal_id' => $rootId,
                'event' => $archive ? self::ARCHIVE : self::RESTORE,
                'metadata' => json_encode(['source' => 'proposal_list_v308', 'selected_version_id' => (int) $proposal->id], JSON_THROW_ON_ERROR),
                'actor_id' => $actor->id,
                'created_at' => now('UTC'),
            ]);
        }, 3);
    }

    /**
     * Resolve links in batches for the displayed versions. A CRM candidate is not a link.
     * V30 pending supersedes V29 evidence; never infer from company name or stage alone.
     *
     * @param  iterable<int, EcProposal>  $proposals
     * @return array<int,list<array{url:string,name:string,source:string,stage:?string}>>
     */
    public static function dealLinks(iterable $proposals): array
    {
        $portal = (string) config('services.hubspot.portal_id', '');
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $portal) !== 1) {
            return [];
        }
        $ids = [];
        $local = [];
        foreach ($proposals as $proposal) {
            $id = (int) $proposal->id;
            $ids[] = $id;
            if ($proposal->hubspot_deal_id) {
                $local[$id][(int) $proposal->hubspot_deal_id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        if (Schema::hasTable('ec_proposal_history_metadata')) {
            foreach (DB::table('ec_proposal_history_metadata')->whereIn('proposal_id', $ids)->whereNotNull('crm_deal_id')->get(['proposal_id', 'crm_deal_id']) as $row) {
                $local[(int) $row->proposal_id][(int) $row->crm_deal_id] = true;
            }
        }
        $localIds = [];
        foreach ($local as $perProposal) {
            foreach (array_keys($perProposal) as $localId) {
                $localIds[$localId] = true;
            }
        }
        $deals = DB::table('hubspot_deals')->whereIn('id', array_keys($localIds))->get(['id', 'hubspot_id', 'name', 'stage_label'])->keyBy('id');
        $latestV30 = [];
        $latestV29 = [];
        // Only the latest event per evidence type is loaded, not the entire audit history.
        foreach ([ProposalCommercialStatusV30::events(), [ProposalAttachmentAcceptanceV29::EVENT]] as $type => $events) {
            $latest = DB::table('ec_proposal_events')->whereIn('proposal_id', $ids)->whereIn('event', $events)
                ->selectRaw('MAX(id) AS id')->groupBy('proposal_id');
            foreach (DB::table('ec_proposal_events')->whereIn('id', $latest)->get(['proposal_id', 'event', 'metadata']) as $row) {
                $record = json_decode((string) $row->metadata, true);
                // A malformed V30 event must not revive an older V29 result.
                $record = is_array($record) ? $record : [];
                if ($type === 0) {
                    $latestV30[(int) $row->proposal_id] = $row->event === ProposalCommercialStatusV30::PREFIX.'pending' ? [] : $record;
                } else {
                    $latestV29[(int) $row->proposal_id] = $record;
                }
            }
        }
        // EC_CRM_DECISION_V309
        $decisions = ProposalCrmDecisionV309::decisions($ids);
        $result = [];
        foreach ($ids as $id) {
            $links = [];
            $decision = $decisions[$id] ?? null;
            if (($decision['mode'] ?? '') === 'none') {
                $result[$id] = [];

                continue;
            }
            if (($decision['mode'] ?? '') === 'linked') {
                if ($decision['external_id'] !== null) {
                    self::addLink($links, $portal, $decision['external_id'], $decision['name'] ?? '', 'Vínculo confirmado pelo gestor', $decision['stage']);
                }
                $result[$id] = array_values($links);

                continue;
            }
            $record = $latestV30[$id] ?? $latestV29[$id] ?? [];
            $attachments = $record['attachments'] ?? [];
            if (is_array($attachments)) {
                foreach ($attachments as $attachment) {
                    if (! is_array($attachment)) {
                        continue;
                    }
                    $externalId = $attachment['deal_id'] ?? null;
                    $name = $attachment['deal_name'] ?? null;
                    if (! is_string($externalId) && ! is_int($externalId)) {
                        continue;
                    }
                    self::addLink($links, $portal, (string) $externalId, is_string($name) ? $name : '', 'Anexo correspondente', self::stageLabel($attachment['stage'] ?? null));
                }
            }
            foreach ($links === [] ? array_keys($local[$id] ?? []) : [] as $localId) {
                $deal = $deals->get($localId);
                if ($deal !== null) {
                    self::addLink($links, $portal, (string) $deal->hubspot_id, (string) $deal->name, 'Vínculo cadastrado', (string) $deal->stage_label);
                }
            }
            $result[$id] = array_values($links);
        }

        return $result;
    }

    /** @param array<string,array{url:string,name:string,source:string,stage:?string}> $links */
    private static function addLink(array &$links, string $portal, string $id, string $name, string $source, ?string $stage = null): void
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1 || isset($links['deal:'.$id])) {
            return;
        }
        $links['deal:'.$id] = [
            'url' => 'https://app.hubspot.com/contacts/'.$portal.'/record/0-3/'.$id,
            'name' => trim($name) !== '' ? $name : 'Negócio #'.$id,
            'source' => $source,
            'stage' => $stage,
        ];
    }

    private static function stageLabel(mixed $stage): ?string
    {
        if (! is_string($stage)) {
            return null;
        }

        return ProposalAttachmentAcceptanceV29::STAGES[$stage] ?? match ($stage) {
            'closedlost' => 'Recusou',
            'decisionmakerboughtin' => 'Proposta apresentada',
            '13185626' => 'Oportunidade Futura',
            '13185627' => 'Descartes',
            '13185628' => 'Leads fora foco',
            default => null,
        };
    }
}
