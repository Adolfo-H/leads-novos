<?php

namespace App\Services\Campaigns;

use App\Models\HubSpotCompany;
use App\Models\HubSpotContact;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\DB;

/** Local read-only screening; company names/domains are exclusion signals, not identity or permission. */
final class CampaignImportEligibilityService
{
    public const LABELS = [
        'suppressed' => 'Bloqueado / descadastrado',
        'sent' => 'Envio anterior ou incerto',
        'active' => 'Campanha em andamento',
        'reply' => 'Resposta anterior registrada',
        'excluded' => 'Excluído da prospecção',
        'client' => 'Cliente identificado',
        'company' => 'Possível empresa cliente',
        'domain' => 'Possível domínio de cliente',
        'deal' => 'Negócio ativo no CRM',
    ];

    /**
     * @param  list<array{email:string,company:string}>  $contacts
     * @return array<string,string>
     */
    public function blocked(array $contacts, int $owner): array
    {
        if ($contacts === []) {
            return [];
        }
        $emails = array_values(array_unique(array_map(
            static fn (string $email): string => CampaignAudience::normalizedEmail($email),
            array_column($contacts, 'email')
        )));
        $blocked = [];
        $companyNamesByEmail = [];
        foreach ($contacts as $contact) {
            $companyNamesByEmail[CampaignAudience::normalizedEmail($contact['email'])][] = $contact['company'];
        }

        // Reuse core CRM client evidence from LeadCrmSituationService and add
        // enabled customer-registry matches without scanning the Receita directory.
        $known = DB::table('company_crm_checks')->where('status', 'client')->select('company_id')
            ->union(DB::table('company_hubspot_leads')->where('work_status', 'converted')->select('company_id'))
            ->union(HubSpotCompany::query()->trustedFiscalLink()->whereNotNull('company_id')
                ->whereHas('commercialDeals', static fn ($deal) => $deal->where('hubspot_deals.is_closed_won', true))->select('company_id')->toBase())
            ->union(DB::table('customer_registry_entries as r')->join('companies as c', 'c.cnpj_root', '=', 'r.cnpj_root')
                ->where('r.enabled', true)->whereNotNull('r.cnpj_root')->select('c.id as company_id'))
            ->union(DB::table('customer_registry_entries as r')->join('companies as c', 'c.normalized_name', '=', 'r.normalized_name')
                ->where('r.enabled', true)->whereNull('r.cnpj_root')->where('r.normalized_name', '<>', '')->select('c.id as company_id'));
        $localIds = DB::query()->fromSub($known, 'known_clients')->select('company_id');
        $trusted = HubSpotCompany::query()->trustedFiscalLink()->whereIn('company_id', clone $localIds)->select('id');
        $hub = HubSpotCompany::query()->where(static function ($q) use ($trusted): void {
            $q->whereIn(DB::raw('LOWER(TRIM(lifecycle_stage))'), ['customer', 'client', 'cliente', 'evangelist'])
                ->orWhereHas('commercialDeals', static fn ($deal) => $deal->where('hubspot_deals.is_closed_won', true))
                ->orWhereIn('id', $trusted);
        });
        $hubIds = (clone $hub)->select('hubspot_companies.id');
        $names = [];
        foreach (DB::table('companies')->whereIn('id', clone $localIds)->pluck('corporate_name') as $name) {
            $this->rememberName($names, (string) $name);
        }
        $domains = [];
        foreach ((clone $hub)->get(['name', 'matched_company_name', 'domain', 'match_source']) as $company) {
            $this->rememberName($names, (string) $company->name);
            if (! HubSpotCompany::isUnsafeFiscalMatchSource($company->match_source)) {
                $this->rememberName($names, (string) $company->matched_company_name);
            }
            $domain = self::domain((string) $company->domain);
            if ($domain !== '') {
                $domains[$domain] = true;
            }
        }
        foreach (array_chunk($emails, 400) as $chunk) {
            $sources = [
                'suppressed' => DB::table('email_campaign_suppressions')->whereIn('normalized_email', $chunk)->pluck('normalized_email'),
                'sent' => DB::table('email_campaign_recipients')->whereIn('normalized_email', $chunk)->where(static function ($q): void {
                    $q->whereIn('status', ['sent', 'uncertain'])->orWhereNotNull('sent_at');
                })->pluck('normalized_email'),
                'active' => DB::table('email_campaign_recipients as r')->join('email_campaigns as c', 'c.id', '=', 'r.email_campaign_id')
                    ->whereIn('r.normalized_email', $chunk)->whereIn('r.status', ['pending', 'reserved', 'sending', 'uncertain'])->whereIn('c.status', ['approved', 'running', 'paused'])->pluck('r.normalized_email'),
                'reply' => DB::table('email_campaign_replies')->whereIn(DB::raw('LOWER(TRIM(from_email))'), $chunk)->pluck('from_email'),
                'excluded' => DB::table('email_campaign_prospecting_exclusions_v83')->where('user_id', $owner)->whereIn('normalized_email', $chunk)->pluck('normalized_email'),
            ];
            foreach ($sources as $reason => $addresses) {
                foreach ($addresses as $address) {
                    $blocked[CampaignAudience::normalizedEmail((string) $address)] ??= $reason;
                }
            }
            $contactsQuery = HubSpotContact::query()->whereIn(DB::raw('LOWER(TRIM(hubspot_contacts.email))'), $chunk);
            $crmContacts = $contactsQuery->get(['email', 'company_name']);
            $candidateNames = [];
            foreach ($chunk as $email) {
                $candidateNames = array_merge($candidateNames, $companyNamesByEmail[$email] ?? []);
            }
            foreach ($crmContacts as $contact) {
                $candidateNames[] = (string) $contact->company_name;
            }
            $normalizedCandidates = array_values(array_unique(array_filter(array_map(
                static fn (string $name): ?string => TextNormalizer::companyName($name),
                $candidateNames
            ))));
            if ($normalizedCandidates !== []) {
                foreach (DB::table('customer_registry_entries')->where('enabled', true)
                    ->whereIn('normalized_name', $normalizedCandidates)->pluck('corporate_name') as $name) {
                    $this->rememberName($names, (string) $name);
                }
            }
            $clientContacts = (clone $contactsQuery)->where(static function ($q) use ($hubIds): void {
                $q->whereIn(DB::raw('LOWER(TRIM(hubspot_contacts.lifecycle_stage))'), ['customer', 'client', 'cliente', 'evangelist'])
                    ->orWhereHas('companies', static fn ($co) => $co->whereIn('hubspot_companies.id', clone $hubIds))
                    ->orWhereHas('deals', static function ($deal) use ($hubIds): void {
                        $deal->where(static function ($d) use ($hubIds): void {
                            $d->where('hubspot_deals.is_closed_won', true)
                                ->orWhereHas('commercialCompanies', static fn ($co) => $co->whereIn('hubspot_companies.id', clone $hubIds));
                        });
                    });
            })->pluck('email');
            $manualClients = DB::table('commercial_contacts')->whereIn('company_id', clone $localIds)->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->pluck('email');
            $receitaClients = DB::table('establishments')->whereIn('company_id', clone $localIds)->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->pluck('email');
            foreach ([$clientContacts, $manualClients, $receitaClients] as $addresses) {
                foreach ($addresses as $email) {
                    $blocked[CampaignAudience::normalizedEmail((string) $email)] ??= 'client';
                }
            }
            foreach ((clone $contactsQuery)->where(static function ($q): void {
                $q->whereHas('deals', static fn ($deal) => $deal->where('hubspot_deals.is_closed', false))
                    ->orWhereHas('companies.commercialDeals', static fn ($deal) => $deal->where('hubspot_deals.is_closed', false));
            })->pluck('email') as $email) {
                $blocked[CampaignAudience::normalizedEmail((string) $email)] ??= 'deal';
            }
            foreach ($crmContacts as $contact) {
                if (isset($names[(string) TextNormalizer::companyName((string) $contact->company_name)])) {
                    $blocked[CampaignAudience::normalizedEmail((string) $contact->email)] ??= 'company';
                }
            }
        }
        foreach ($contacts as $contact) {
            $email = CampaignAudience::normalizedEmail($contact['email']);
            if (isset($names[(string) TextNormalizer::companyName($contact['company'])])) {
                $blocked[$email] ??= 'company';
            }
            $domain = self::domain(substr(strrchr($contact['email'], '@') ?: '', 1));
            if ($domain !== '' && isset($domains[$domain])) {
                $blocked[$email] ??= 'domain';
            }
        }

        return $blocked;
    }

    /** @param array<string,true> $names */
    private function rememberName(array &$names, string $name): void
    {
        $normalized = TextNormalizer::companyName($name);
        if ($normalized !== null && strlen($normalized) >= 3) {
            $names[$normalized] = true;
        }
    }

    private static function domain(string $value): string
    {
        $value = strtolower(trim($value));
        if (str_contains($value, '://')) {
            $value = (string) parse_url($value, PHP_URL_HOST);
        }
        $value = preg_replace('/^www\./', '', $value) ?? '';
        if (preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/D', $value) !== 1 || in_array($value, ['gmail.com', 'hotmail.com', 'hotmail.com.br', 'outlook.com', 'live.com', 'yahoo.com', 'yahoo.com.br', 'icloud.com', 'bol.com.br', 'uol.com.br', 'terra.com.br', 'aol.com', 'msn.com', 'proton.me', 'protonmail.com', 'me.com', 'gmx.com'], true)) {
            return '';
        }

        return $value;
    }
}
