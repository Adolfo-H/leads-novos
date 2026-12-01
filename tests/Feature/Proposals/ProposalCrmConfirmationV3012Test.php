<?php

// EC_EXCLUSIVE_NO_HUBSPOT_V3014

// EC_CRM_CONFIRMATION_V3012

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalCrmDecisionV309;
use App\Services\Proposals\ProposalCrmLinkLabelV3011;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['services.hubspot.portal_id' => '21358298']);
});

function v3012Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

/** @return array{EcProposal, HubSpotCompany, HubSpotDeal} */
function v3012Fixture(bool $withRawDeal = false): array
{
    $company = HubSpotCompany::query()->create(['hubspot_id' => '931201', 'name' => 'Empresa V3012']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '931202', 'name' => 'Negócio sugerido V3012', 'stage_id' => '13185626', 'stage_label' => 'Oportunidade Futura', 'pipeline_id' => 'default']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $company->id, 'hubspot_deal_id' => $deal->id, 'is_primary' => true]);
    $p = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'imported', 'status' => 'imported', 'client_name' => 'Empresa V3012 pendente', 'service_codes' => ['RETROATIVAS'], 'hubspot_company_id' => $company->id, 'hubspot_deal_id' => $withRawDeal ? $deal->id : null, 'monthly_final' => null, 'one_time_final' => '3231.29']);
    DB::table('ec_proposal_history_metadata')->insert([
        'proposal_id' => $p->id, 'document_sha256' => hash('sha256', 'V3012-'.$p->id), 'title' => 'Proposta V3012', 'document_name' => 'teste-v3012.pdf', 'services' => '["RETROATIVAS"]', 'commercial_status' => 'sent_history', 'extraction_status' => 'extracted', 'crm_match' => 'company_only', 'crm_company_id' => $company->id, 'crm_deal_id' => $withRawDeal ? $deal->id : null, 'one_time_amount' => '3231.29', 'evidence' => json_encode(['crm_v4' => ['generic_candidate' => $deal->id, 'company_candidates' => [$company->id], 'deal_candidates' => [$deal->id]]], JSON_THROW_ON_ERROR), 'updated_at' => now(),
    ]);
    DB::table('ec_proposal_events')->insert([
        'proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.'waiting',
        'metadata' => json_encode(['state' => 'waiting', 'attachments' => [
            ['deal_id' => '931202', 'deal_name' => 'Negócio sugerido V3012', 'stage' => '13185626', 'original_name' => 'teste-v3012.pdf', 'file_id' => '931204', 'method' => 'sha256'],
            ['deal_id' => '931203', 'deal_name' => 'Outro anexo correspondente', 'stage' => '13185626', 'original_name' => 'teste-v3012.pdf', 'file_id' => '931205', 'method' => 'sha256'],
        ]], JSON_THROW_ON_ERROR), 'created_at' => now(),
    ]);

    return [$p, $company, $deal];
}

it('mantém a proposta histórica com anexos correspondentes pendente na lista e no detalhe até confirmação explícita', function (): void {
    [$p, $company, $deal] = v3012Fixture();
    $actor = v3012Actor();
    expect(ProposalCrmDecisionV309::detail((int) $p->id)['mode'])->toBe('automatic')
        ->and(ProposalCrmLinkLabelV3011::context($p)['state'])->toBe('pending')
        ->and(ProposalListActionsV308::dealLinks([$p])[$p->id])->toHaveCount(2);
    $this->actingAs($actor)->get(route('proposals.index', ['hist_q' => $p->client_name, 'hist_status' => 'waiting']))->assertOk()->assertSee('data-crm-link-state="pending"', false)->assertSee('Aguardando vínculo')->assertDontSee('data-crm-link-state="linked"', false)->assertSee('/record/0-3/931202');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('data-crm-link-state="pending"', false)->assertSee('Aguardando vínculo')->assertDontSee('data-crm-link-state="linked"', false)->assertSee('Negócio sugerido · não confirmado');
    $this->post(route('proposals.history-crm.confirm', $p), ['company_external_id' => (string) $company->hubspot_id, 'deal_external_id' => (string) $deal->hubspot_id, 'confirm_crm' => '1'])->assertRedirect(route('proposals.show', $p));
    expect(ProposalCrmLinkLabelV3011::context($p->refresh())['state'])->toBe('linked');
    $this->get(route('proposals.index', ['hist_q' => $p->client_name, 'hist_status' => 'waiting']))->assertOk()->assertSee('data-crm-link-state="linked"', false)->assertSee('Vinculada ao HubSpot');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('data-crm-link-state="linked"', false)->assertSee('Vinculada ao HubSpot');
    expect($p->refresh()->status)->toBe('imported')->and($p->accepted_at)->toBeNull()->and((string) $p->one_time_final)->toBe('3231.29');
    Http::assertNothingSent();
});

it('não confunde um id de negócio cadastrado automaticamente com confirmação manual', function (): void {
    [$p] = v3012Fixture(true);
    expect(ProposalCrmDecisionV309::detail((int) $p->id)['mode'])->toBe('automatic')->and(ProposalCrmLinkLabelV3011::context($p)['state'])->toBe('pending');
    $this->actingAs(v3012Actor())->get(route('proposals.show', $p))->assertOk()->assertSee('data-crm-link-state="pending"', false)->assertSee('Negócio sugerido · não confirmado')->assertDontSee('data-crm-link-state="linked"', false);
    $this->get(route('proposals.index', ['hist_q' => $p->client_name]))->assertOk()->assertSee('data-crm-link-state="pending"', false)->assertDontSee('data-crm-link-state="linked"', false);
    Http::assertNothingSent();
});

it('volta a aguardar vínculo se o par confirmado não estiver mais associado no espelho', function (): void {
    [$p, $company, $deal] = v3012Fixture();
    $this->actingAs(v3012Actor())->post(route('proposals.history-crm.confirm', $p), ['company_external_id' => (string) $company->hubspot_id, 'deal_external_id' => (string) $deal->hubspot_id, 'confirm_crm' => '1'])->assertRedirect();
    expect(ProposalCrmLinkLabelV3011::context($p->refresh())['state'])->toBe('linked');
    DB::table('hubspot_company_deal')->where('hubspot_deal_id', $deal->id)->delete();
    expect(ProposalCrmLinkLabelV3011::context($p->refresh())['state'])->toBe('pending');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('data-crm-link-state="pending"', false)->assertDontSee('Vínculo confirmado pelo gestor');
    Http::assertNothingSent();
});

it('preserva situação histórica e mostra ausência de negócio como categoria exclusiva', function (): void {
    [$p] = v3012Fixture();
    $this->actingAs(v3012Actor())->post(route('proposals.crm-none-v309', $p), ['confirm_no_deal' => '1'])->assertRedirect();
    expect(ProposalCrmLinkLabelV3011::context($p->refresh())['state'])->toBe('none')->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('waiting')->and(ProposalListActionsV308::archived($p))->toBeFalse();
    $list = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'waiting']));
    expect($list['page']->total())->toBe(0)->and($list['counts']['waiting'])->toBe(0)->and($list['counts']['no_hubspot'])->toBe(1);
    $this->get(route('proposals.index', ['hist_status' => 'no_hubspot']))->assertOk()->assertSee('data-crm-link-state="none"', false)->assertSee('Sem negócio no HubSpot');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('data-crm-link-state="none"', false);
    Http::assertNothingSent();
});

it('distingue proposta sem candidato da proposta com anexo pendente independentemente do portal configurado', function (): void {
    [$p] = v3012Fixture();
    $other = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'sent', 'client_name' => 'Sem candidato', 'service_codes' => ['LICENCIAMENTO']]);
    config(['services.hubspot.portal_id' => '']);
    $contexts = ProposalCrmLinkLabelV3011::contexts([$p, $other]);
    expect($contexts[$p->id]['state'])->toBe('pending')->and($contexts[$other->id]['state'])->toBe('unlinked');
    Http::assertNothingSent();
});
