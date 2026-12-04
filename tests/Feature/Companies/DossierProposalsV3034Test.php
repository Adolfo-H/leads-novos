<?php

use App\Models\Company;
use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\DossierProposalReadModelV3034;
use App\Services\Proposals\ProposalCrmDecisionV309;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config(['services.hubspot.portal_id' => '21358298']);
});

/** @return array{Company, HubSpotCompany, HubSpotDeal, User} */
function v3034Dossier(): array
{
    $actor = User::factory()->create(['email_verified_at' => now(), 'commercial_role' => User::ROLE_MANAGER]);
    $company = Company::query()->create(['cnpj_root' => '99595202', 'corporate_name' => 'Empresa V3034']);
    $hub = HubSpotCompany::query()->create(['company_id' => $company->id, 'hubspot_id' => '8303401', 'name' => 'Empresa V3034', 'match_source' => 'manual_verified']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '8303402', 'name' => 'Negócio V3034', 'pipeline_id' => 'default', 'stage_label' => 'Proposta apresentada', 'amount' => '13389.91', 'currency' => 'BRL']);
    $hub->deals()->attach($deal->id, ['is_primary' => true]);

    return [$company, $hub, $deal, $actor];
}

function v3034Proposal(HubSpotCompany $hub, HubSpotDeal $deal, array $extra = [], bool $confirm = true): EcProposal
{
    $p = EcProposal::query()->create($extra + [
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'issued', 'client_name' => 'Empresa V3034',
        'hubspot_company_id' => $hub->id, 'hubspot_deal_id' => $deal->id, 'service_codes' => ['LICENCIAMENTO'],
        'proposal_numbers' => ['LICENCIAMENTO' => 1062], 'issued_on' => '2026-12-04', 'monthly_final' => '836.87', 'one_time_final' => '3347.47',
        'price_snapshot' => ['items' => ['LICENCIAMENTO' => ['monthly' => '836.87', 'implementation' => '3347.47', 'one_time' => '0.00']]],
    ]);
    if ($confirm) {
        DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => 'proposal_hubspot_link_v305', 'metadata' => '{}', 'created_at' => now()]);
    }

    return $p;
}

function v3034Pdf(EcProposal $p, string $kind = 'proposal_pdf', bool $exists = true): void
{
    $bytes = '%PDF-1.4 V3034';
    $path = 'proposals/v3034/'.$p->id.'.pdf';
    if ($exists) {
        Storage::disk('local')->put($path, $bytes);
    }
    $p->documents()->create(['kind' => $kind, 'service' => 'LICENCIAMENTO', 'storage_path' => $path, 'original_name' => 'EC_V3034.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]);
}

it('exibe valor, PDF e atalhos no dossiê sem alterar proposta ou fazer chamadas externas', function (): void {
    [$company, $hub, $deal, $actor] = v3034Dossier();
    $p = v3034Proposal($hub, $deal);
    v3034Pdf($p);
    $old = HubSpotDeal::query()->create(['hubspot_id' => '8303403', 'name' => 'Negócio antigo sem proposta']);
    $hub->deals()->attach($old->id, ['is_primary' => true]);
    $before = $p->refresh()->getAttributes();
    $this->actingAs($actor)->get(route('companies.show', $company))->assertOk()
        ->assertSee('data-dossier-proposals-v3034', false)
        ->assertSee('Negócios e propostas da empresa')
        ->assertSee('EC 2026/1062')->assertSee('Licenciamento')->assertSee('R$ 836,87/mês')->assertSee('Implantação: R$ 3.347,47')
        ->assertSee('R$ 13.389,91')->assertSee('Baixar PDF')->assertSee(route('proposals.show', $p), false)
        ->assertSee(route('proposals.document', [$p, $p->documents()->firstOrFail()]), false)
        ->assertSee('https://app.hubspot.com/contacts/21358298/record/0-3/8303402', false)
        ->assertSee('Negócio antigo sem proposta')->assertSee('Sem proposta vinculada confirmada');
    expect($p->refresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
});

it('restringe as propostas ao par fiscal e comercial confirmado e preserva a versão vigente', function (): void {
    [$company, $hub, $deal, $actor] = v3034Dossier();
    $p = v3034Proposal($hub, $deal);
    v3034Proposal($hub, $deal, ['parent_id' => $p->id, 'revision' => 1, 'status' => 'draft']);
    v3034Proposal($hub, $deal, ['client_name' => 'Candidato sem decisão'], false);
    $none = v3034Proposal($hub, $deal);
    DB::table('ec_proposal_events')->insert(['proposal_id' => $none->id, 'event' => ProposalCrmDecisionV309::NONE, 'metadata' => '{}', 'created_at' => now()]);
    $archived = v3034Proposal($hub, $deal);
    DB::table('ec_proposal_events')->insert(['proposal_id' => $archived->id, 'event' => ProposalListActionsV308::ARCHIVE, 'metadata' => '{}', 'created_at' => now()]);
    $other = HubSpotCompany::query()->create(['hubspot_id' => '8303404', 'name' => 'Outra empresa']);
    $other->deals()->attach($deal->id, ['is_primary' => false]);
    v3034Proposal($other, $deal);
    $rows = app(DossierProposalReadModelV3034::class)->forDeals($company, $actor, [(int) $deal->id]);
    expect(array_map(fn (EcProposal $row) => $row->id, $rows[$deal->id]))->toBe([$p->id]);
    Http::assertNothingSent();
});

it('mantém valor histórico declarado, referência e original sem aplicar preços novos', function (): void {
    [$company, $hub, $deal, $actor] = v3034Dossier();
    $p = v3034Proposal($hub, $deal, ['origin' => 'imported', 'status' => 'imported', 'proposal_numbers' => null, 'monthly_final' => '999.99']);
    v3034Pdf($p, 'historical_pdf');
    DB::table('ec_proposal_history_metadata')->insert([
        'proposal_id' => $p->id, 'document_sha256' => str_repeat('a', 64), 'title' => 'Proposta histórica V3034', 'document_name' => 'EC_V3034.pdf',
        'historic_year' => 2024, 'historic_number' => '267', 'issued_on' => '2024-07-22', 'services' => '["LICENCIAMENTO"]',
        'commercial_status' => 'sent_history', 'extraction_status' => 'extracted', 'crm_match' => 'manual_confirmed', 'crm_company_id' => $hub->id, 'crm_deal_id' => $deal->id,
        'monthly_amount' => '3992.80', 'one_time_amount' => '5000.00', 'evidence' => json_encode(['finance_v2' => ['implantation_amount' => '5000.00', 'monthly_state' => 'identified']], JSON_THROW_ON_ERROR), 'updated_at' => now(),
    ]);
    $this->actingAs($actor)->get(route('companies.show', $company))->assertOk()->assertSee('Proposta histórica V3034')->assertSee('R$ 3.992,80')->assertSee('R$ 5.000,00')->assertSee('Baixar PDF');
    expect($p->refresh()->monthly_final)->toBe('999.99');
    Http::assertNothingSent();
});

it('permite vendedor autorizado, não anuncia PDF ausente e bloqueia perfil não comercial', function (): void {
    [$company, $hub, $deal] = v3034Dossier();
    $p = v3034Proposal($hub, $deal);
    v3034Pdf($p, 'proposal_pdf', false);
    $seller = User::factory()->create(['email_verified_at' => now(), 'commercial_role' => User::ROLE_SELLER]);
    $this->actingAs($seller)->get(route('companies.show', $company))->assertOk()->assertSee('Sem PDF disponível')->assertSee(route('proposals.show', $p), false)->assertDontSee(route('proposals.document', [$p, $p->documents()->firstOrFail()]), false);
    // Simula um perfil sem acesso somente em memória; a coluna é NOT NULL.
    $visitor = User::factory()->create(['email_verified_at' => now(), 'commercial_role' => User::ROLE_MANAGER]);
    $visitor->forceFill(['commercial_role' => 'visitor']);
    expect($visitor->isCommercialManager())->toBeFalse()
        ->and($visitor->isCommercialSeller())->toBeFalse();
    expect(app(DossierProposalReadModelV3034::class)->forDeals($company, $visitor, [(int) $deal->id]))->toBe([]);
    expect($visitor->fresh()->commercial_role)->toBe(User::ROLE_MANAGER);
    Http::assertNothingSent();
});
