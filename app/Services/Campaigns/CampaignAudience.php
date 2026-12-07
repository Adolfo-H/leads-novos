<?php

namespace App\Services\Campaigns;

use App\Models\EmailCampaignSuppression;
use App\Services\Contacts\ReceitaContactChannels;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use stdClass;

/**
 * Diretório para campanhas. Um contato HubSpot = uma pessoa, mesmo com múltiplas associações.
 * O campo company_name do HubSpot é informativo, NUNCA um vínculo fiscal.
 * A Receita não gera destinatários pessoais fictícios.
 */
final class CampaignAudience
{
    // EC_RECEITA_UNIFIED_V10: inclui somente e-mails reais de estabelecimentos, sem criar pessoas.

    public static function normalizedEmail(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    /** @return LengthAwarePaginator<int, stdClass> */
    public function paginate(string $search, string $origin, int $page = 1): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, stdClass> $results */
        $results = $this->query($search, $origin)
            ->orderBy('person_name')->orderBy('source_key')
            ->paginate(12, ['*'], 'audiencePage', max(1, $page));

        return $results;
    }

    /** @return list<string> */
    public function allMatchingKeys(string $search, string $origin, int $cap): array
    {
        $keys = $this->query($search, $origin)
            ->orderBy('source_key')->limit($cap + 1)->pluck('source_key')->all();

        if (count($keys) > $cap) {
            throw new InvalidArgumentException('A seleção filtrada ultrapassa o limite desta campanha. Refine a pesquisa.');
        }

        return array_values(array_map(static fn (mixed $key): string => (string) $key, $keys));
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{source_key:string,email:string,normalized_email:string,contact_name:string,company_name:string,job_title:string,suppressed:bool}>
     */
    public function resolve(array $keys, ?int $importOwnerId = null): array
    {
        $cap = CampaignRecipientCapacityV3040::limit();
        $keys = array_values(array_unique($keys));
        if (count($keys) > $cap) {
            throw new InvalidArgumentException('A campanha ultrapassa o limite de destinatários configurado.');
        }

        if ($keys === []) {
            return [];
        }

        /** @var Collection<string, stdClass> $people */
        $people = collect();
        // Imported UUIDs do not require scanning the three general sources. Bound each query.
        $regularKeys = array_values(array_filter($keys, static fn (string $key): bool => ! str_starts_with($key, 'import:')));
        foreach (array_chunk($regularKeys, 400) as $chunk) {
            foreach ($this->query('', 'all')->whereIn('source_key', $chunk)->get(['source_key', 'email', 'person_name', 'company_name', 'job_title']) as $person) {
                $people->put((string) $person->source_key, $person);
            }
        }

        // Imported contacts never appear in the general directory / bulk filtered selection.
        // Only reviewed records owned by the current commercial manager can resolve.
        $importKeys = array_values(array_filter($keys, static fn (string $key): bool => preg_match('/^import:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $key) === 1));
        if ($importKeys !== []) {
            $ownerId = $importOwnerId ?? (int) auth()->id();
            if ($ownerId > 0 && Schema::hasTable('email_campaign_import_contacts')) {
                $ids = array_map(static fn (string $key): string => substr($key, 7), $importKeys);
                foreach (array_chunk($ids, 400) as $chunk) {
                    $imports = DB::table('email_campaign_import_contacts')
                        ->where('owner_id', $ownerId)->whereIn('id', $chunk)
                        ->whereNotNull('reviewed_at')->whereNotNull('permission_reference')
                        ->selectRaw("('import:' || CAST(id AS VARCHAR)) AS source_key")
                        ->addSelect(['email', 'person_name', 'company_name', 'job_title'])->get();
                    foreach ($imports as $person) {
                        $people->put((string) $person->source_key, $person);
                    }
                }
            }
        }

        $eligible = [];
        $usedEmails = [];
        foreach ($keys as $key) {
            $person = $people->get($key);
            if ($person === null) {
                continue;
            }

            $normal = self::normalizedEmail((string) $person->email);
            if (filter_var($normal, FILTER_VALIDATE_EMAIL) === false || isset($usedEmails[$normal])) {
                continue;
            }
            $usedEmails[$normal] = true;
            $eligible[$key] = [
                'person' => $person,
                'normalized_email' => $normal,
            ];
        }

        if ($eligible === []) {
            return [];
        }

        $suppressedEmails = [];
        foreach (array_chunk(array_keys($usedEmails), 400) as $chunk) {
            foreach (EmailCampaignSuppression::query()->whereIn('normalized_email', $chunk)->pluck('normalized_email') as $email) {
                $suppressedEmails[(string) $email] = true;
            }
        }
        $results = [];
        foreach ($keys as $key) {
            if (! isset($eligible[$key])) {
                continue;
            }
            $person = $eligible[$key]['person'];
            $normal = $eligible[$key]['normalized_email'];
            $results[] = [
                'source_key' => $key,
                'email' => $normal,
                'normalized_email' => $normal,
                'contact_name' => mb_substr(trim((string) $person->person_name), 0, 180),
                'company_name' => mb_substr((string) $person->company_name, 0, 255),
                'job_title' => mb_substr((string) $person->job_title, 0, 180),
                'suppressed' => isset($suppressedEmails[$normal]),
            ];
        }

        return $results;
    }

    private function query(string $search, string $origin): Builder
    {
        $hubspot = DB::table('hubspot_contacts as h')
            ->selectRaw("('hubspot:' || CAST(h.hubspot_id AS VARCHAR)) AS source_key")
            ->selectRaw("TRIM(COALESCE(h.first_name, '') || ' ' || COALESCE(h.last_name, '')) AS person_name")
            ->selectRaw('h.email AS email, h.job_title AS job_title, h.company_name AS company_name')
            ->selectRaw("'hubspot' AS origin")
            ->whereNotNull('h.email')->where('h.email', '<>', '');

        $manual = DB::table('commercial_contacts as m')
            ->leftJoin('companies as c', 'c.id', '=', 'm.company_id')
            ->selectRaw("('manual:' || CAST(m.id AS VARCHAR)) AS source_key")
            ->selectRaw('m.name AS person_name, m.email AS email, m.job_title AS job_title, c.corporate_name AS company_name')
            ->selectRaw("'manual' AS origin")
            ->whereNotNull('m.email')->where('m.email', '<>', '');

        $receita = ReceitaContactChannels::withEmail()
            ->selectRaw("('receita:' || CAST(e.uuid AS VARCHAR)) AS source_key")
            ->selectRaw("'Equipe' AS person_name")
            ->selectRaw("e.email AS email, 'Canal cadastral da Receita' AS job_title, rc.corporate_name AS company_name")
            ->selectRaw("'receita' AS origin");

        $query = DB::query()->fromSub($hubspot->unionAll($manual)->unionAll($receita), 'audience')
            ->select('audience.*');

        if (in_array($origin, ['hubspot', 'manual', 'receita'], true)) {
            $query->where('origin', $origin);
        }

        $search = mb_strtolower(trim(mb_substr($search, 0, 120)));
        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(static function (Builder $q) use ($like): void {
                $q->whereRaw("LOWER(COALESCE(person_name, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(company_name, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(job_title, '')) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        return $query;
    }
}
