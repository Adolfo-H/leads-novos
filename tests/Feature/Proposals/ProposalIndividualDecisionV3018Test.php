<?php

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalCrmDecisionV309;
use App\Services\Proposals\ProposalIndividualDecisionV3018;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['services.hubspot.portal_id' => '21358298']);
});

function v3018Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

/** @return array{EcProposal,EcProposal,HubSpotDeal} */
function v3018SharedDeal(): array
{
    $company = HubSpotCompany::query()->create(['hubspot_id' => '930181', 'name' => 'Empresa V3018']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '930182', 'name' => 'Negócio compartilhado', 'pipeline_id' => 'default', 'stage_id' => 'closedwon', 'stage_label' => 'Negócio fechado']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $company->id, 'hubspot_deal_id' => $deal->id, 'is_primary' => true]);
    $rows = [];
    foreach (['LICENCIAMENTO', 'RETROATIVAS'] as $code) {
        $p = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'imported', 'status' => 'imported', 'client_name' => 'Empresa V3018 '.$code, 'service_codes' => [$code], 'hubspot_company_id' => $company->id, 'hubspot_deal_id' => $deal->id, 'monthly_final' => '500.00']);
        DB::table('ec_proposal_history_metadata')->insert(['proposal_id' => $p->id, 'document_sha256' => hash('sha256', 'v3018-'.$p->id), 'title' => 'Proposta '.$code, 'document_name' => 'v3018.pdf', 'services' => json_encode([$code], JSON_THROW_ON_ERROR), 'commercial_status' => 'sent_history', 'extraction_status' => 'extracted', 'crm_match' => 'manual_confirmed', 'crm_company_id' => $company->id, 'crm_deal_id' => $deal->id, 'evidence' => '{}', 'updated_at' => now()]);
        $rows[] = $p;
    }

    return [$rows[0], $rows[1], $deal];
}

it('permite recusar retroativas e manter licenciamento aceito no mesmo negocio', function (): void {
    [$lic, $retro, $deal] = v3018SharedDeal();
    $actor = v3018Actor();
    $reader = app(HistoricalProposalReadModel::class);
    expect($reader->listing(Request::create('/propostas'))['counts']['accepted'])->toBe(2);
    $this->actingAs($actor)->post(route('proposals.individual-status-v3018', $retro), ['individual_state' => 'declined', 'individual_reason' => 'Cliente aceitou somente o licenciamento.'])->assertRedirect(route('proposals.show', $retro));
    $after = $reader->listing(Request::create('/propostas', 'GET', ['hist_status' => 'declined']));
    expect($after['counts']['accepted'])->toBe(1)->and($after['counts']['declined'])->toBe(1)->and($after['counts']['total'])->toBe(2)->and($after['page']->total())->toBe(1);
    expect(ProposalCommercialStatusV30::displayEffective((int) $lic->id, 'imported'))->toBe('accepted')
        ->and(ProposalCommercialStatusV30::displayEffective((int) $retro->id, 'imported'))->toBe('declined')
        ->and($retro->refresh()->status)->toBe('imported')->and($retro->accepted_at)->toBeNull()
        ->and((int) $retro->hubspot_deal_id)->toBe((int) $deal->id)->and($deal->refresh()->stage_id)->toBe('closedwon');
    $this->get(route('proposals.index', ['hist_status' => 'declined']))->assertOk()->assertSee('data-proposal-display-status="declined"', false)->assertSee('Decisão individual')->assertSee('Vinculada ao HubSpot');
    $this->get(route('proposals.show', $retro))->assertOk()->assertSee('data-individual-decision-v3018="declined"', false)->assertSee('Cliente aceitou somente o licenciamento.');
    Http::assertNothingSent();
});

it('mantem a decisao individual mesmo depois de nova evidencia ou mudanca de etapa e permite voltar ao automatico', function (): void {
    [, $p, $deal] = v3018SharedDeal();
    $actor = v3018Actor();
    $service = app(ProposalIndividualDecisionV3018::class);
    $service->set($actor, $p, 'declined', 'Recusa desta proposta confirmada.');
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.'accepted', 'metadata' => '{}', 'created_at' => now()]);
    expect(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'imported'))->toBe('declined');
    $deal->forceFill(['stage_id' => '13185626', 'stage_label' => 'Oportunidade Futura'])->save();
    expect(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'imported'))->toBe('declined');
    $service->set($actor, $p, 'automatic', 'Gestor voltou a acompanhar a etapa do negócio.');
    expect(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'imported'))->toBe('waiting')->and(ProposalIndividualDecisionV3018::history((int) $p->id))->toHaveCount(2);
    Http::assertNothingSent();
});

it('protege aceite formal ausencia de negocio arquivamento e acesso do vendedor', function (): void {
    [$lic, $retro] = v3018SharedDeal();
    $url = route('proposals.individual-status-v3018', $retro);
    $data = ['individual_state' => 'declined', 'individual_reason' => 'Decisão comercial confirmada.'];
    $this->actingAs(v3018Actor(false))->post($url, $data)->assertForbidden();
    $actor = v3018Actor();
    $this->actingAs($actor)->post($url, ['individual_state' => 'invalid'])->assertSessionHasErrors(['individual_state', 'individual_reason']);
    $lic->forceFill(['status' => 'accepted', 'accepted_at' => now('UTC'), 'acceptance_evidence' => 'Aceite formal anterior'])->save();
    $this->post(route('proposals.individual-status-v3018', $lic), $data)->assertSessionHasErrors('individual_state');
    expect($lic->refresh()->status)->toBe('accepted');
    app(ProposalCrmDecisionV309::class)->markNone($actor, $retro);
    $this->post($url, $data)->assertSessionHasErrors('individual_state');
    expect(ProposalCommercialStatusV30::displayEffective((int) $retro->id, 'imported'))->toBe('no_hubspot');
    app(ProposalListActionsV308::class)->setArchived($actor, $retro, true);
    expect(ProposalIndividualDecisionV3018::editable($retro))->toBeFalse();
    expect(ProposalIndividualDecisionV3018::history((int) $retro->id))->toBe([]);
    Http::assertNothingSent();
});

it('filtra aceites automaticos ainda sem decisao individual', function (): void {
    [$lic, $retro] = v3018SharedDeal();
    $actor = v3018Actor();
    app(ProposalIndividualDecisionV3018::class)->set($actor, $lic, 'accepted', 'Licenciamento aceito individualmente.');
    $r = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'accepted_review']));
    expect($r['counts']['accepted'])->toBe(2)->and($r['page']->total())->toBe(1)->and((int) $r['page']->items()[0]->id)->toBe((int) $retro->id);
    Http::assertNothingSent();
});
