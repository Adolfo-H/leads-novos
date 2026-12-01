<?php

// EC_EXCLUSIVE_NO_HUBSPOT_V3014

// EC_CRM_VISIBILITY_V3010

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalCrmDecisionV309;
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

function v309Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

/** @return array{EcProposal,HubSpotCompany,HubSpotDeal} */
function v309Fixture(string $origin = 'imported', string $status = 'imported'): array
{
    $c = HubSpotCompany::query()->create(['hubspot_id' => '930901', 'name' => 'Empresa V309']);
    $d = HubSpotDeal::query()->create(['hubspot_id' => '930902', 'name' => 'Negócio confirmado V309', 'pipeline_id' => 'default', 'stage_id' => 'closedwon', 'stage_label' => 'Negócio fechado']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $c->id, 'hubspot_deal_id' => $d->id, 'is_primary' => true]);
    $p = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => $origin, 'status' => $status, 'client_name' => 'Empresa V309', 'service_codes' => ['LICENCIAMENTO'], 'hubspot_company_id' => $c->id, 'monthly_final' => '912.50', 'one_time_final' => '2000.00']);
    if ($origin === 'imported') {
        DB::table('ec_proposal_history_metadata')->insert(['proposal_id' => $p->id, 'document_sha256' => str_repeat('a', 64), 'title' => 'Proposta V309', 'document_name' => 'teste-v309.pdf', 'services' => '["LICENCIAMENTO"]', 'commercial_status' => 'sent_history', 'extraction_status' => 'extracted', 'crm_match' => 'company_only', 'crm_company_id' => $c->id, 'evidence' => '{}', 'updated_at' => now()]);
    }
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.'discarded', 'metadata' => json_encode(['state' => 'discarded', 'attachments' => [['deal_id' => '930903', 'deal_name' => 'Anexo de negócio anterior', 'stage' => '13185627', 'original_name' => 'teste-v309.pdf', 'file_id' => '1234', 'method' => 'sha256']]], JSON_THROW_ON_ERROR), 'created_at' => now()]);

    return [$p, $c, $d];
}

it('prioriza vínculo confirmado pelo gestor sobre anexo anterior e mantém formal e valores', function (): void {
    [$p, $c, $d] = v309Fixture();
    $p->forceFill(['hubspot_deal_id' => $d->id])->save();
    DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->update(['crm_match' => 'manual_confirmed', 'crm_deal_id' => $d->id]);
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('accepted');
    $r = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'accepted']));
    expect($r['counts']['accepted'])->toBe(1)->and($r['counts']['discarded'])->toBe(0)->and($r['page']->total())->toBe(1);
    $links = ProposalListActionsV308::dealLinks([$p])[$p->id];
    expect($links)->toHaveCount(1)->and($links[0]['url'])->toEndWith('/930902');
    $this->actingAs(v309Actor())->get(route('proposals.index'))->assertOk()->assertSee('Aceita')->assertSee('Vinculada ao HubSpot')->assertSee('Negócio fechado')->assertDontSee('Anexo de negócio anterior');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('Vínculo confirmado pelo gestor')->assertDontSee('Situação no HubSpot: Descartada');
    expect($p->refresh()->status)->toBe('imported')->and($p->accepted_at)->toBeNull()->and((string) $p->monthly_final)->toBe('912.50');
    $d->forceFill(['stage_id' => '13185626', 'stage_label' => 'Oportunidade Futura'])->save();
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('waiting');
    Http::assertNothingSent();
});

it('permite confirmar associação secundária real no histórico e bloqueia empresa sem vínculo', function (): void {
    [$p, $c, $d] = v309Fixture();
    $primary = HubSpotCompany::query()->create(['hubspot_id' => '930904', 'name' => 'Grupo principal']);
    DB::table('hubspot_company_deal')->where('hubspot_deal_id', $d->id)->update(['is_primary' => false]);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $primary->id, 'hubspot_deal_id' => $d->id, 'is_primary' => true]);
    $unrelated = HubSpotCompany::query()->create(['hubspot_id' => '930905', 'name' => 'Empresa sem relação']);
    $this->actingAs(v309Actor())->post(route('proposals.history-crm.confirm', $p), ['company_external_id' => (string) $unrelated->hubspot_id, 'deal_external_id' => '930902', 'confirm_crm' => '1'])->assertSessionHasErrors('deal_external_id');
    $d->forceFill(['stage_id' => '13185626', 'stage_label' => 'Oportunidade Futura'])->save();
    $this->post(route('proposals.history-crm.confirm', $p), ['company_external_id' => '930901', 'deal_external_id' => 'https://app.hubspot.com/contacts/21358298/record/0-3/930902', 'confirm_crm' => '1'])->assertRedirect(route('proposals.show', $p));
    expect((int) $p->refresh()->hubspot_deal_id)->toBe((int) $d->id)->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('waiting')->and($p->accepted_at)->toBeNull();
    Http::assertNothingSent();
});

it('marca ausência de negócio, suprime evidência anterior na projeção e permite vincular depois', function (): void {
    [$p, $c, $d] = v309Fixture();
    $p->forceFill(['hubspot_deal_id' => $d->id])->save();
    DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->update(['crm_match' => 'manual_confirmed', 'crm_deal_id' => $d->id]);
    $this->actingAs(v309Actor())->post(route('proposals.crm-none-v309', $p), ['confirm_no_deal' => '1'])->assertRedirect(route('proposals.show', $p));
    $this->post(route('proposals.crm-none-v309', $p), ['confirm_no_deal' => '1'])->assertRedirect();
    expect(ProposalCrmDecisionV309::detail((int) $p->id)['mode'])->toBe('none')->and($p->refresh()->hubspot_deal_id)->toBeNull()->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('accepted')->and(ProposalListActionsV308::dealLinks([$p])[$p->id])->toBe([]);
    expect(DB::table('ec_proposal_events')->where('event', ProposalCrmDecisionV309::NONE)->count())->toBe(1)->and(DB::table('ec_proposal_events')->where('event', ProposalCommercialStatusV30::PREFIX.'discarded')->count())->toBe(1);
    $r = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'no_hubspot']));
    expect($r['page']->total())->toBe(1)->and($r['counts']['no_hubspot'])->toBe(1)->and($r['counts']['discarded'])->toBe(0)->and($r['counts']['accepted'])->toBe(0);
    $this->get(route('proposals.index', ['hist_status' => 'no_hubspot']))->assertOk()->assertSee('Sem negócio no HubSpot')->assertDontSee('Anexo de negócio anterior');
    $this->get(route('proposals.show', $p))->assertOk()->assertSee('Sem negócio no HubSpot');
    $this->post(route('proposals.history-crm.confirm', $p), ['company_external_id' => '930901', 'deal_external_id' => '930902', 'confirm_crm' => '1'])->assertRedirect();
    expect(ProposalCrmDecisionV309::detail((int) $p->id)['mode'])->toBe('linked')->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('accepted');
    Http::assertNothingSent();
});

it('preserva aceite formal e exige gestor e confirmação na marcação sem negócio', function (): void {
    [$p] = v309Fixture('new', 'accepted');
    $route = route('proposals.crm-none-v309', $p);
    $this->actingAs(v309Actor(false))->post($route, ['confirm_no_deal' => '1'])->assertForbidden();
    $this->actingAs(v309Actor())->post($route)->assertSessionHasErrors('confirm_no_deal');
    $this->post($route, ['confirm_no_deal' => '1'])->assertRedirect();
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'accepted'))->toBe('accepted')->and($p->refresh()->status)->toBe('accepted');
    Http::assertNothingSent();
});

it('permite associação secundária nativa apenas com confirmação específica e preserva a situação formal', function (): void {
    [$p, $c, $d] = v309Fixture('new', 'issued');
    $primary = HubSpotCompany::query()->create(['hubspot_id' => '930904', 'name' => 'Grupo principal']);
    DB::table('hubspot_company_deal')->where('hubspot_deal_id', $d->id)->update(['is_primary' => false]);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $primary->id, 'hubspot_deal_id' => $d->id, 'is_primary' => true]);
    $this->actingAs(v309Actor())->post(route('proposals.deal-link-v305', $p), ['deal_external_id' => '930902', 'confirm_link' => '1'])->assertSessionHasErrors('deal_lookup');
    $this->post(route('proposals.deal-link-v305', $p), ['deal_external_id' => '930902', 'confirm_link' => '1', 'confirm_secondary' => '1'])->assertRedirect();
    expect((int) $p->refresh()->hubspot_deal_id)->toBe((int) $d->id)->and($p->status)->toBe('issued')->and(ProposalCommercialStatusV30::effective((int) $p->id, 'issued'))->toBe('accepted');
    Http::assertNothingSent();
});
