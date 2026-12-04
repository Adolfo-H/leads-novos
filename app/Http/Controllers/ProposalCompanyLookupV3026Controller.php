<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Support\Cnpj;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Busca local de clientes para rascunhos. Não cria ou altera empresas, negócios ou propostas. */
final class ProposalCompanyLookupV3026Controller extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && ($actor->isCommercialManager() || $actor->isCommercialSeller()), 403);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'id' => ['nullable', 'integer', 'min:1'],
        ]);

        if (! empty($data['id'])) {
            $record = HubSpotCompany::query()->findOrFail((int) $data['id']);

            return response()->json($this->details($record))->header('Cache-Control', 'private, no-store');
        }

        $term = trim((string) ($data['q'] ?? ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['items' => [], 'has_more' => false])->header('Cache-Control', 'private, no-store');
        }
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));
        $pattern = '%'.$escaped.'%';
        $root = Cnpj::normalize($term);
        $isRoot = preg_match('/^[0-9]{8}$/D', $root) === 1;
        $isFull = Cnpj::isValid($term);
        $normalized = mb_strtoupper(Str::ascii($term));
        $normalized = trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $normalized));
        $fiscalPattern = '%'.$normalized.'%';
        $query = HubSpotCompany::query()->where(function (Builder $query) use ($pattern, $root, $isRoot, $isFull, $normalized, $fiscalPattern): void {
            $query->whereRaw("LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!'", [$pattern]);
            $query->orWhere(function (Builder $safe) use ($pattern, $root, $isRoot, $isFull, $normalized, $fiscalPattern): void {
                $safe->trustedFiscalLink()->where(function (Builder $fiscal) use ($pattern, $root, $isRoot, $isFull, $normalized, $fiscalPattern): void {
                    $fiscal->whereRaw("LOWER(COALESCE(matched_company_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    if ($normalized !== '') {
                        $fiscal->orWhereHas('prospectorCompany', fn (Builder $local) => $local->where('normalized_name', 'like', $fiscalPattern));
                    }
                    if ($isRoot || $isFull) {
                        $fiscal->orWhere('matched_cnpj_root', substr($root, 0, 8));
                        $fiscal->orWhereHas('prospectorCompany', fn (Builder $local) => $local->where('cnpj_root', substr($root, 0, 8)));
                    }
                });
            });
        });
        $rows = $query->orderByRaw("CASE WHEN LOWER(COALESCE(name, '')) = ? THEN 0 WHEN LOWER(COALESCE(name, '')) LIKE ? ESCAPE '!' THEN 1 ELSE 2 END", [mb_strtolower($term), $escaped.'%'])
            ->orderBy('name')->orderBy('id')->limit(26)->get(['id', 'name', 'hubspot_id', 'matched_company_name', 'matched_cnpj_root', 'match_source', 'company_id', 'city', 'state']);
        $items = $rows->take(25)->map(function (HubSpotCompany $company): array {
            $safe = ! HubSpotCompany::isUnsafeFiscalMatchSource($company->match_source);

            return [
                'id' => (string) $company->id,
                'name' => $this->label($company),
                'legal_name' => $safe ? $this->clean($company->matched_company_name, 220) : null,
                'root' => $safe ? $this->validRoot($company->matched_cnpj_root) : null,
                'city' => $this->clean($company->city, 120),
                'state' => $this->clean($company->state, 80),
                'reference' => (string) $company->hubspot_id,
            ];
        })->values();

        return response()->json(['items' => $items, 'has_more' => $rows->count() > 25])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function details(HubSpotCompany $record): array
    {
        $result = $this->identity($record);
        // Seleção explícita: não escolhe um negócio pelo status ou pela ordem da lista.
        $deals = $record->deals()->orderBy('hubspot_deals.name')->orderBy('hubspot_deals.id')
            ->get(['hubspot_deals.id', 'hubspot_deals.name', 'hubspot_deals.stage_label', 'hubspot_deals.hubspot_id'])
            ->map(fn (HubSpotDeal $deal): array => [
                'id' => (string) $deal->id,
                'name' => $this->clean($deal->name, 220) ?? 'Negócio HubSpot '.$deal->hubspot_id,
                'stage' => $this->clean($deal->stage_label, 100),
            ])->values();

        return array_merge($result, [
            'id' => (string) $record->id,
            'name' => $this->label($record),
            'deals' => $deals,
        ]);
    }

    private function label(HubSpotCompany $record): string
    {
        return $this->clean($record->name, 220) ?? 'Empresa HubSpot '.$record->hubspot_id;
    }

    /**
     * Usa somente vínculo fiscal confiável ou CNPJ explícito da própria Company.
     * Não deriva um CNPJ de domínio, negócios, contatos, notas ou nome semelhante.
     *
     * @return array<string, mixed>
     */
    private function identity(HubSpotCompany $record): array
    {
        $result = [
            'client_name' => $this->label($record),
            'client_cnpj' => null,
            'company_id' => null,
            'fantasy_name' => null,
            'city' => $this->clean($record->city, 120),
            'state' => $this->clean($record->state, 80),
            'registration_status' => null,
            'source' => 'Cadastro HubSpot',
            'notice' => 'CNPJ fiscal não confirmado. Complete a razão social e o CNPJ, se disponíveis.',
        ];
        $safe = ! HubSpotCompany::isUnsafeFiscalMatchSource($record->match_source);
        $explicit = $this->explicitCnpjs($record->raw_properties);
        $roots = array_values(array_unique(array_map(fn (string $cnpj): string => Cnpj::root($cnpj), $explicit)));
        if (count($roots) > 1) {
            $result['notice'] = 'Há CNPJs de raízes distintas no cadastro HubSpot. Confira a identidade fiscal manualmente.';

            return $result;
        }
        $linked = $safe && $record->hasTrustedFiscalLink() ? $record->prospectorCompany()->first() : null;
        $root = $linked instanceof Company ? $this->validRoot($linked->cnpj_root) : null;
        $matched = $safe && $this->clean($record->match_source, 150) !== null ? $this->validRoot($record->matched_cnpj_root) : null;
        if (($root !== null && $matched !== null && $root !== $matched)
            || ($roots !== [] && (($root !== null && $root !== $roots[0]) || ($matched !== null && $matched !== $roots[0])))) {
            $result['notice'] = 'O CNPJ explícito e o vínculo fiscal cadastrado divergem. Confira os dados antes de preencher.';

            return $result;
        }
        $root = $root ?? $matched ?? ($roots[0] ?? null);
        if ($root === null) {
            if (! $safe) {
                $result['notice'] = 'Vínculo fiscal não confiável: nenhum dado de outra empresa foi reaproveitado.';
            }

            return $result;
        }
        $cnpj = count($explicit) === 1 ? $explicit[0] : null;
        if ($cnpj !== null) {
            $result['client_cnpj'] = Cnpj::format($cnpj);
            $result['notice'] = 'CNPJ explícito do HubSpot. Confira a razão social.';
        }
        $local = $linked instanceof Company ? $linked : Company::query()->where('cnpj_root', $root)->first();
        if ($local instanceof Company) {
            // Não propaga vínculo fiscal não confiável do espelho para a proposta.
            $result['company_id'] = $linked instanceof Company ? (string) $linked->id : null;
            $result['client_name'] = $this->clean($local->corporate_name, 220) ?? $result['client_name'];
            $result['source'] = 'Cadastro fiscal local';
            $result['notice'] = 'Razão social do cadastro fiscal local; confira o estabelecimento.';
            if (count($explicit) <= 1) {
                $establishment = $cnpj === null
                    ? $local->matrix()->first()
                    : $local->establishments()->where('cnpj', $cnpj)->first();
                if ($establishment !== null) {
                    $attributes = $establishment->getAttributes();
                    $verified = $this->establishmentCnpj($attributes, $root);
                    if ($verified !== null && ($cnpj === null || $verified === $cnpj)) {
                        return $this->withEstablishment($result, $attributes, $verified, $cnpj === null);
                    }
                }
            }
        }
        if (count($explicit) > 1) {
            $result['notice'] = 'Mais de um estabelecimento consta no HubSpot. Informe o CNPJ correto manualmente.';

            return $result;
        }
        // Se o cadastro local não tem o estabelecimento, consulta a base Receita já instalada.
        // Consulta curta, somente por raiz comprovada e apenas após a seleção, sem persistência.
        $group = $this->receitaGroup($root);
        if ($group !== null) {
            $candidate = $this->selectEstablishment($group, $root, $cnpj);
            if ($candidate !== null) {
                $result['client_name'] = $this->clean(data_get($group, 'company.corporate_name'), 220) ?? $result['client_name'];
                $result['source'] = 'Receita Federal · base local';
                $verified = $this->establishmentCnpj($candidate, $root);
                if ($verified !== null) {
                    return $this->withEstablishment($result, $candidate, $verified, $cnpj === null);
                }
            }
        }
        $result['notice'] = $cnpj !== null
            ? 'CNPJ explícito no HubSpot; não foi possível confirmar o estabelecimento na Receita local.'
            : 'Estabelecimento não identificado na base fiscal disponível. Complete o CNPJ manualmente.';

        return $result;
    }

    /** @return list<string> */
    private function explicitCnpjs(mixed $properties): array
    {
        if (! is_array($properties)) {
            return [];
        }
        $valid = [];
        foreach ($properties as $key => $value) {
            $field = preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii((string) $key)));
            if (! in_array($field, ['cnpj', 'cnpjdaempresa', 'cnpjdamatriz', 'cnpjmatriz', 'cnpjprincipal', 'cnpjcpf'], true)
                || ! is_string($value) || ! Cnpj::isValid($value)) {
                continue;
            }
            $valid[] = Cnpj::normalize($value);
        }

        return array_values(array_unique($valid));
    }

    private function validRoot(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $root = mb_strtoupper(trim($value));

        return preg_match('/^[A-Z0-9]{8}$/D', $root) === 1 ? $root : null;
    }

    /** @param array<string, mixed> $establishment */
    private function establishmentCnpj(array $establishment, string $root): ?string
    {
        $value = $establishment['cnpj'] ?? null;
        if (! is_string($value) || ! Cnpj::isValid($value) || Cnpj::root($value) !== $root) {
            return null;
        }

        return Cnpj::normalize($value);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $establishment
     * @return array<string, mixed>
     */
    private function withEstablishment(array $result, array $establishment, string $cnpj, bool $matrix): array
    {
        $result['client_cnpj'] = Cnpj::format($cnpj);
        $result['fantasy_name'] = $this->clean($establishment['fantasy_name'] ?? null, 220);
        $result['city'] = $this->clean($establishment['municipality_name'] ?? null, 120);
        $result['state'] = $this->clean($establishment['state'] ?? null, 80);
        $result['registration_status'] = $this->clean($establishment['registration_status'] ?? null, 80);
        $result['notice'] = $matrix ? 'CNPJ da matriz sugerido pelo cadastro fiscal. Confirme se a proposta é para esse estabelecimento.' : 'CNPJ do estabelecimento informado no HubSpot, conferido na base fiscal.';

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function receitaGroup(string $root): ?array
    {
        $base = rtrim((string) config('services.receita_local.base_url'), '/');
        if ($base === '') {
            return null;
        }
        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(7)->get($base.'/groups/'.rawurlencode($root));
            if (! $response->successful()) {
                return null;
            }
            $data = $response->json();

            return is_array($data) ? $data : null;
        } catch (Throwable) {
            // A indisponibilidade da fonte não bloqueia a elaboração manual do rascunho.
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>|null
     */
    private function selectEstablishment(array $group, string $root, ?string $cnpj): ?array
    {
        $entries = $group['establishments'] ?? null;
        if (! is_array($entries)) {
            return null;
        }
        $matches = [];
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_array($entry['establishment'] ?? null)) {
                continue;
            }
            $establishment = $entry['establishment'];
            $verified = $this->establishmentCnpj($establishment, $root);
            if ($verified !== null && ($cnpj !== null ? $verified === $cnpj : ($establishment['type'] ?? null) === 'matrix')) {
                $matches[] = $establishment;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
