<?php

namespace App\Services\Proposals;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Commercial projection only; never mutates the formal workflow or commercial documents. */
final class ProposalCommercialStatusV30
{
    public const STAGES = [
        'decisionmakerboughtin' => 'presented', 'contractsent' => 'accepted',
        '14249606' => 'accepted', '14249607' => 'accepted', 'closedwon' => 'accepted',
        'closedlost' => 'declined', '13185626' => 'waiting',
        '13185627' => 'discarded', '13185628' => 'out_of_focus',
    ];

    public const LABELS = [
        'accepted' => 'Aceita', 'declined' => 'Recusada', 'presented' => 'Apresentada / em negociação',
        'waiting' => 'Em espera', 'discarded' => 'Descartada', 'out_of_focus' => 'Fora de foco',
        'pending' => 'Sem confirmação atual', 'draft' => 'Rascunho', 'issued' => 'Emitida',
        'sent' => 'Enviada', 'imported' => 'Emitida / enviada', 'partially_accepted' => 'Aceite parcial',
        'generation_failed' => 'Erro de PDF', 'generating' => 'Gerando',
        'no_hubspot' => 'Sem negócio no HubSpot',
    ];

    public const PREFIX = 'crm_attachment_status_v30_';

    /** @return list<string> */
    public static function events(): array
    {
        return array_map(static fn (string $state): string => self::PREFIX.$state, [...array_values(array_unique(self::STAGES)), 'pending']);
    }

    /**
     * Fixed SQL; no interpolated user values.
     * Compatible with PostgreSQL and SQLite.
     *
     * @return literal-string
     */
    public static function sql(): string
    {
        // EC_INDIVIDUAL_DECISION_V3018: decision for this version, before the CRM projection.
        return 'COALESCE('.ProposalIndividualDecisionV3018::activeSql().', '.self::automaticSql().')';
    }

    /** @return literal-string */
    private static function automaticSql(): string
    {
        // EC_CRM_DECISION_V309
        // EC_CRM_VISIBILITY_V3010
        $automatic = <<<'SQL'
        (CASE WHEN ec_proposals.status IN ('imported','issued','sent','partially_accepted') THEN COALESCE(
            (SELECT CASE v30.event
                WHEN 'crm_attachment_status_v30_presented' THEN 'presented'
                WHEN 'crm_attachment_status_v30_accepted' THEN 'accepted'
                WHEN 'crm_attachment_status_v30_declined' THEN 'declined'
                WHEN 'crm_attachment_status_v30_waiting' THEN 'waiting'
                WHEN 'crm_attachment_status_v30_discarded' THEN 'discarded'
                WHEN 'crm_attachment_status_v30_out_of_focus' THEN 'out_of_focus'
                ELSE ec_proposals.status END
             FROM ec_proposal_events AS v30
             WHERE v30.proposal_id = ec_proposals.id
               AND v30.event IN ('crm_attachment_status_v30_presented','crm_attachment_status_v30_accepted','crm_attachment_status_v30_declined','crm_attachment_status_v30_waiting','crm_attachment_status_v30_discarded','crm_attachment_status_v30_out_of_focus','crm_attachment_status_v30_pending')
             ORDER BY v30.id DESC LIMIT 1),
            (CASE WHEN EXISTS (SELECT 1 FROM ec_proposal_events AS v29 WHERE v29.proposal_id = ec_proposals.id AND v29.event = 'crm_attachment_acceptance_v29') THEN 'accepted' ELSE ec_proposals.status END)
        ) ELSE ec_proposals.status END)
        SQL;

        return "(CASE WHEN ec_proposals.status IN ('imported','issued','sent','partially_accepted') AND ".ProposalCrmDecisionV309::decisionSql()." = 'none' THEN (CASE WHEN ec_proposals.status = 'partially_accepted' THEN ec_proposals.status ELSE COALESCE(".ProposalCrmVisibilityV3010::frozenSql().", ec_proposals.status) END) WHEN ec_proposals.status IN ('imported','issued','sent') AND ".ProposalCrmDecisionV309::decisionSql()." = 'linked' THEN COALESCE(".ProposalCrmDecisionV309::linkedStateSql().", ec_proposals.status) WHEN ec_proposals.status = 'partially_accepted' AND ".ProposalCrmDecisionV309::decisionSql()." = 'linked' THEN ec_proposals.status ELSE ".$automatic.' END)';
    }

    /**
     * EC_EXCLUSIVE_NO_HUBSPOT_V3014: absence is a mutually exclusive displayed category.
     * The previous commercial and formal records remain untouched.
     *
     * @return literal-string
     */
    public static function displaySql(): string
    {
        return '(CASE WHEN '.ProposalCrmDecisionV309::decisionSql()." = 'none' THEN 'no_hubspot' ELSE ".self::sql().' END)';
    }

    public static function displayEffective(int $id, string $formal): string
    {
        $row = DB::table('ec_proposals')->where('ec_proposals.id', $id)->selectRaw(self::displaySql().' AS displayed3014')->first();
        $value = $row?->displayed3014;

        return is_string($value) ? $value : $formal;
    }

    /** @return array<string,mixed>|null */
    public static function evidence(int $id): ?array
    {
        $row = DB::table('ec_proposal_events')->where('proposal_id', $id)->whereIn('event', self::events())->orderByDesc('id')->first(['event', 'metadata']);
        if ($row === null) {
            return null;
        }
        $record = json_decode((string) $row->metadata, true);

        return is_array($record) ? $record : null;
    }

    public static function effective(int $id, string $formal): string
    {
        $row = DB::table('ec_proposals')->where('ec_proposals.id', $id)->selectRaw(self::sql().' AS effective309')->first();

        $value = $row?->effective309;

        return is_string($value) ? $value : $formal;
    }

    /** @return array<string,mixed>|null */
    public static function report(): ?array
    {
        $disk = Storage::disk('local');
        $path = 'proposals/status-audit-v30_2/latest.json';
        if (! $disk->exists($path)) {
            return null;
        }
        $report = json_decode((string) $disk->get($path), true);

        return is_array($report) && ($report['version'] ?? null) === 30 ? $report : null;
    }

    private static function originalPath(string $path, string $sha): ?string
    {
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($path));
        if ($root === false || $file === false || ! str_starts_with($file, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR) || ! is_file($file) || ! is_readable($file) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1 || hash_file('sha256', $file) !== $sha) {
            return null;
        }

        return $file;
    }

    /** @return array{documents:list<array<string,mixed>>,invalid:list<array<string,mixed>>} */
    public function inventory(): array
    {
        $documents = [];
        $invalid = [];
        $rows = DB::table('ec_proposal_documents as d')->join('ec_proposals as p', 'p.id', '=', 'd.proposal_id')
            ->whereIn('p.status', ['imported', 'issued', 'sent', 'accepted', 'partially_accepted', 'declined'])
            ->whereIn('d.kind', ['historical_pdf', 'historical_original', 'proposal_pdf', 'consolidated_pdf'])
            ->orderBy('d.id')->get(['d.*']);
        foreach ($rows as $row) {
            $path = self::originalPath((string) $row->storage_path, (string) $row->sha256);
            if ($path === null) {
                $invalid[] = ['document_id' => (int) $row->id, 'proposal_id' => (int) $row->proposal_id, 'reason' => 'Original ausente ou alterado'];

                continue;
            }
            $documents[] = ['document_id' => (int) $row->id, 'proposal_id' => (int) $row->proposal_id, 'sha256' => (string) $row->sha256, 'kind' => (string) $row->kind, 'service' => $row->service, 'original_name' => (string) $row->original_name, 'local_path' => $path];
        }

        return compact('documents', 'invalid');
    }

    /**
     * Accepts only the report of the local authenticated scanner. A conflict never decides a status.
     * The workflow (status, accepted_at, service codes, prices, documents and ledger) is untouched.
     *
     * @param  array<string,mixed>  $report
     * @return array<string,mixed>
     */
    public function process(array $report, bool $apply): array
    {
        if (($report['version'] ?? null) !== 30 || ! is_array($report['matches'] ?? null) || ! is_array($report['deals'] ?? null)) {
            throw new RuntimeException('Relatório V30 inválido.');
        }
        $eligible = [];
        foreach ($report['deals'] as $d) {
            if (is_array($d) && isset(self::STAGES[(string) ($d['stage'] ?? '')])) {
                $eligible[(string) $d['id']] = (string) $d['stage'];
            }
        }
        $groups = [];
        foreach ($report['matches'] as $m) {
            if (! is_array($m) || ! isset($m['proposal_id'], $m['document_id'], $m['deal_id'], $m['stage'], $m['sha256'], $m['remote_sha256'], $m['file_id'], $m['match_method'], $m['activity_id'], $m['activity_type'])) {
                throw new RuntimeException('Evidência incompleta.');
            }
            if (($eligible[(string) $m['deal_id']] ?? null) !== $m['stage'] || ! in_array($m['activity_type'], ['notes', 'emails', 'calls', 'meetings', 'tasks'], true) || preg_match('/^[a-f0-9]{64}$/D', (string) $m['remote_sha256']) !== 1 || ! in_array($m['match_method'], ['sha256', 'pdf_visual_text_exact'], true) || ($m['match_method'] === 'sha256' && $m['remote_sha256'] !== $m['sha256']) || ($m['match_method'] === 'pdf_visual_text_exact' && preg_match('/^[a-f0-9]{64}$/D', (string) ($m['fingerprint'] ?? '')) !== 1)) {
                throw new RuntimeException('Prova de arquivo ou etapa inválida.');
            }
            $groups[(int) $m['proposal_id']][] = $m;
        }
        $blocked = [];
        foreach (['conflicts', 'candidates'] as $key) {
            foreach ((array) ($report[$key] ?? []) as $item) {
                if (is_array($item)) {
                    foreach ((array) ($item['proposal_ids'] ?? []) as $id) {
                        $blocked[(int) $id] = true;
                    }
                }
            }
        }
        $complete = ($report['complete'] ?? false) === true && empty($report['local_invalid']);

        return DB::transaction(function () use ($groups, $blocked, $report, $apply, $complete): array {
            $classified = [];
            $pending = [];
            $changed = 0;
            $counts = array_fill_keys(array_unique(self::STAGES), 0);
            $covered = [];
            // Prior attachment evidence remains an audit trail even if the current scan cannot confirm it.
            $priorIds = DB::table('ec_proposal_events')->whereIn('event', [...self::events(), ProposalAttachmentAcceptanceV29::EVENT])->distinct()->pluck('proposal_id')->map(static fn ($id): int => (int) $id)->all();
            $ids = array_unique([...array_keys($groups), ...array_keys($blocked), ...$priorIds]);
            sort($ids);
            foreach ($ids as $id) {
                $id = (int) $id;
                $query = DB::table('ec_proposals')->where('id', $id);
                $p = ($apply ? $query->lockForUpdate() : $query)->first();
                if ($p === null || ! in_array($p->status, ['imported', 'issued', 'sent', 'accepted', 'partially_accepted', 'declined'], true)) {
                    continue;
                }
                $docs = DB::table('ec_proposal_documents')->where('proposal_id', $id)->whereIn('kind', ['historical_pdf', 'historical_original', 'proposal_pdf', 'consolidated_pdf'])->get()->keyBy('id');
                $matches = $groups[$id] ?? [];
                $states = [];
                $originals = [];
                $services = [];
                $verified = [];
                $consolidated = false;
                foreach ($matches as $m) {
                    $doc = $docs->get((int) $m['document_id']);
                    if ($doc === null || $doc->sha256 !== $m['sha256'] || self::originalPath((string) $doc->storage_path, (string) $doc->sha256) === null) {
                        throw new RuntimeException('Original mudou durante a conferência: '.$id);
                    }
                    $state = self::STAGES[(string) $m['stage']];
                    $states[$state] = true;
                    if (in_array($doc->kind, ['historical_pdf', 'historical_original'], true)) {
                        $originals[(string) $doc->sha256] = true;
                    } elseif ($doc->kind === 'proposal_pdf' && is_string($doc->service)) {
                        $services[$doc->service] = true;
                    } elseif ($doc->kind === 'consolidated_pdf') {
                        $consolidated = true;
                    }
                    $verified[] = ['document_id' => (int) $doc->id, 'original_name' => (string) $doc->original_name, 'sha256' => (string) $doc->sha256, 'remote_sha256' => (string) $m['remote_sha256'], 'method' => (string) $m['match_method'], 'fingerprint' => $m['fingerprint'] ?? null, 'deal_id' => (string) $m['deal_id'], 'deal_name' => (string) ($m['deal_name'] ?? ''), 'stage' => (string) $m['stage'], 'file_id' => (string) $m['file_id'], 'activity_type' => (string) $m['activity_type'], 'activity_id' => (string) $m['activity_id']];
                }
                $required = $docs->filter(static fn ($d): bool => in_array($d->kind, ['historical_pdf', 'historical_original'], true))->pluck('sha256')->unique()->all();
                $codes = json_decode((string) $p->service_codes, true);
                $full = $p->origin === 'imported' ? ($required !== [] && array_diff($required, array_keys($originals)) === []) : ($consolidated || (is_array($codes) && $codes !== [] && array_diff($codes, array_keys($services)) === []));
                $state = count($states) === 1 && $full && ! isset($blocked[$id]) ? (string) array_key_first($states) : null;
                $previous = self::evidence($id);
                $previousState = $previous['state'] ?? (ProposalAttachmentAcceptanceV29::verified($id) ? 'accepted' : null);
                $formalConflict = ($p->status === 'accepted' && $state !== 'accepted') || ($p->status === 'declined' && $state !== 'declined') || ($p->status === 'partially_accepted' && $state !== 'accepted');
                $reason = null;
                if ($state === null) {
                    $reason = isset($blocked[$id]) || count($states) > 1 ? 'Correspondência ambígua ou etapas divergentes' : 'Sem prova integral nesta leitura';
                } elseif ($formalConflict) {
                    $reason = 'Situação formal preservada; divergência com o CRM';
                } elseif (! $complete && is_string($previousState) && $previousState !== 'pending' && $previousState !== $state) {
                    $reason = 'Leitura parcial não substitui uma prova anterior divergente';
                }
                if ($reason !== null) {
                    $pending[] = ['proposal_id' => $id, 'client_name' => (string) $p->client_name, 'reason' => $reason, 'attachments' => $verified];
                    if ($apply && $complete && is_string($previousState) && $previousState !== 'pending' && ! $formalConflict) {
                        self::write($id, 'pending', $report, $verified, $reason);
                        $changed++;
                    }

                    continue;
                }
                $counts[$state]++;
                $classified[] = ['proposal_id' => $id, 'client_name' => (string) $p->client_name, 'state' => $state, 'attachments' => $verified];
                foreach ($verified as $a) {
                    $covered[$a['deal_id']] = true;
                }
                if ($apply && ($previousState !== $state || ($previous['attachments'] ?? null) !== $verified || ($previous['complete'] ?? null) !== $complete)) {
                    self::write($id, $state, $report, $verified, null);
                    $changed++;
                }
            }

            return ['mode' => $apply ? 'apply' : 'preview', 'counts' => $counts, 'classified' => $classified, 'pending' => $pending, 'changed' => $changed, 'covered_deal_ids' => array_map('strval', array_keys($covered))];
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $report
     * @param  list<array<string,mixed>>  $attachments
     */
    private static function write(int $id, string $state, array $report, array $attachments, ?string $reason): void
    {
        $record = ['state' => $state, 'source' => 'hubspot_attachment_v30', 'checked_at' => (string) ($report['checked_at'] ?? ''), 'complete' => ($report['complete'] ?? false) === true && empty($report['local_invalid']), 'reason' => $reason, 'attachments' => $attachments];
        DB::table('ec_proposal_events')->insert(['proposal_id' => $id, 'event' => self::PREFIX.$state, 'metadata' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'actor_id' => null, 'created_at' => now('UTC')]);
    }
}
