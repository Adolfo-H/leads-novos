<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A decision belongs to a proposal/version, not to a CRM deal. */
final class ProposalIndividualDecisionV3018
{
    public const PREFIX = 'proposal_individual_v3018_';

    public const OPTIONS = [
        'automatic' => 'Automática (etapa do negócio)',
        'accepted' => 'Aceita',
        'declined' => 'Recusada',
        'presented' => 'Apresentada / em negociação',
        'waiting' => 'Em espera',
        'discarded' => 'Descartada',
        'out_of_focus' => 'Fora de foco',
        'sent' => 'Enviada',
    ];

    /** @return list<string> */
    public static function events(): array
    {
        return array_map(static fn (string $state): string => self::PREFIX.$state, array_keys(self::OPTIONS));
    }

    /** @return literal-string */
    public static function decisionSql(): string
    {
        return <<<'SQL'
            (SELECT CASE i3018.event
                WHEN 'proposal_individual_v3018_accepted' THEN 'accepted'
                WHEN 'proposal_individual_v3018_declined' THEN 'declined'
                WHEN 'proposal_individual_v3018_presented' THEN 'presented'
                WHEN 'proposal_individual_v3018_waiting' THEN 'waiting'
                WHEN 'proposal_individual_v3018_discarded' THEN 'discarded'
                WHEN 'proposal_individual_v3018_out_of_focus' THEN 'out_of_focus'
                WHEN 'proposal_individual_v3018_sent' THEN 'sent'
                ELSE NULL END
             FROM ec_proposal_events AS i3018
             WHERE i3018.proposal_id = ec_proposals.id
               AND i3018.event IN ('proposal_individual_v3018_accepted','proposal_individual_v3018_declined','proposal_individual_v3018_presented','proposal_individual_v3018_waiting','proposal_individual_v3018_discarded','proposal_individual_v3018_out_of_focus','proposal_individual_v3018_sent','proposal_individual_v3018_automatic')
             ORDER BY i3018.id DESC LIMIT 1)
            SQL;
    }

    /** @return literal-string */
    public static function activeSql(): string
    {
        return "(CASE WHEN ec_proposals.status IN ('imported','issued','sent') AND ".ProposalCrmDecisionV309::decisionSql()." <> 'none' THEN ".self::decisionSql().' ELSE NULL END)';
    }

    public static function active(int $id): ?string
    {
        $row = DB::table('ec_proposals')->where('id', $id)->selectRaw(self::activeSql().' AS individual3018')->first();
        $value = $row?->individual3018;

        return is_string($value) ? $value : null;
    }

    /** @return list<array{state:string,note:string,source:string,actor:string,created_at:string}> */
    public static function history(int $id): array
    {
        $rows = DB::table('ec_proposal_events as ev')->leftJoin('users as u', 'u.id', '=', 'ev.actor_id')
            ->where('ev.proposal_id', $id)->whereIn('ev.event', self::events())
            ->orderByDesc('ev.id')->limit(20)->get(['ev.event', 'ev.metadata', 'ev.created_at', 'u.name']);
        $result = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row->metadata, true);
            $meta = is_array($meta) ? $meta : [];
            $result[] = [
                'state' => substr((string) $row->event, strlen(self::PREFIX)),
                'note' => (string) ($meta['reason'] ?? ''),
                'source' => (string) ($meta['source'] ?? ''),
                'actor' => (string) ($row->name ?? 'Correção registrada sem usuário identificado'),
                'created_at' => (string) $row->created_at,
            ];
        }

        return $result;
    }

    public static function editable(EcProposal $proposal): bool
    {
        return in_array($proposal->status, ['imported', 'issued', 'sent'], true)
            && ProposalCrmDecisionV309::detail((int) $proposal->id)['mode'] !== 'none'
            && ! ProposalListActionsV308::archived($proposal);
    }

    public function set(User $actor, EcProposal $proposal, string $state, string $reason): void
    {
        abort_unless($actor->isCommercialManager(), 403);
        $reason = trim($reason);
        if (! array_key_exists($state, self::OPTIONS) || mb_strlen($reason) < 8 || mb_strlen($reason) > 1500) {
            throw ValidationException::withMessages(['individual_reason' => 'Informe uma situação válida e uma justificativa de 8 a 1500 caracteres.']);
        }
        DB::transaction(function () use ($actor, $proposal, $state, $reason): void {
            $p = EcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if (! self::editable($p)) {
                throw ValidationException::withMessages(['individual_state' => 'A decisão individual não pode alterar rascunhos, propostas arquivadas, ausência de negócio ou um aceite/recusa formal já registrado.']);
            }
            $id = (int) $p->id;
            $previous = self::active($id);
            $history = self::history($id);
            if ($history !== [] && $history[0]['state'] === $state && $history[0]['note'] === $reason) {
                return;
            }
            app(ProposalWorkflow::class)->event($p, $actor, self::PREFIX.$state, [
                'source' => 'manager_individual_decision',
                'reason' => $reason,
                'previous_individual' => $previous,
                'previous_commercial' => ProposalCommercialStatusV30::displayEffective($id, (string) $p->status),
            ]);
        }, 3);
    }
}
