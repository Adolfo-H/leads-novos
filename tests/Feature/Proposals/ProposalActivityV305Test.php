<?php

// EC_PROPOSAL_ACTIVITY_V305

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\ProposalActivityV305;
use App\Services\Proposals\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

function v305Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now(), 'name' => 'Comercial V305']);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

/** @return array{0:EcProposal,1:HubSpotCompany,2:HubSpotDeal} */
function v305Fixture(): array
{
    $company = HubSpotCompany::query()->create(['hubspot_id' => '930501', 'name' => 'Empresa V305']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '930502', 'name' => 'Empresa V305 - Acompanhamento', 'stage_label' => 'Proposta apresentada']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $company->id, 'hubspot_deal_id' => $deal->id, 'is_primary' => true]);
    $proposal = EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'issued', 'client_name' => 'Empresa V305',
        'service_codes' => ['ACOMPANHAMENTO'], 'proposal_numbers' => ['ACOMPANHAMENTO' => 1059],
        'hubspot_company_id' => $company->id, 'price_date' => '2026-11-30', 'issued_on' => '2026-11-30',
        'monthly_final' => '636.00', 'one_time_final' => '0.00', 'license_status' => 'ATIVO',
    ]);

    return [$proposal, $company, $deal];
}

it('seleciona negócio da empresa na proposta e registra vínculo sem alterar situação ou documentos', function (): void {
    $actor = v305Actor();
    [$original, $company, $deal] = v305Fixture();
    $revision = app(ProposalWorkflow::class)->createRevision($actor, $original);
    $revision->forceFill(['status' => 'sent', 'issued_on' => '2026-11-30'])->save();
    $this->actingAs($actor)->get(route('proposals.show', $revision))->assertOk()->assertSee('Vincular negócio existente')->assertSee($deal->name)->assertSee('Histórico de andamentos');
    $params = ['deal_external_id' => (string) $deal->hubspot_id, 'confirm_link' => '1'];
    $this->post(route('proposals.deal-link-v305', $revision), $params)->assertRedirect(route('proposals.show', $revision));
    $this->post(route('proposals.deal-link-v305', $revision), $params)->assertRedirect(route('proposals.show', $revision));
    expect((int) $revision->refresh()->hubspot_deal_id)->toBe((int) $deal->id)
        ->and($revision->status)->toBe('sent')->and($revision->accepted_at)->toBeNull()
        ->and($original->refresh()->hubspot_deal_id)->toBeNull()
        ->and($revision->proposal_numbers)->toBe($original->proposal_numbers)
        ->and(DB::table('ec_proposal_events')->where('event', ProposalActivityV305::LINK_EVENT)->count())->toBe(1)
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    $this->get(route('proposals.show', $revision))->assertOk()->assertSee('Negócio vinculado')->assertSee('Alterar vínculo do negócio');
    Http::assertNothingSent();
});

it('impede vincular negócio de outra empresa ou de associação principal ambígua', function (): void {
    [$p, $company, $deal] = v305Fixture();
    $other = HubSpotCompany::query()->create(['hubspot_id' => '930503', 'name' => 'Outra empresa']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $other->id, 'hubspot_deal_id' => $deal->id, 'is_primary' => true]);
    expect(ProposalActivityV305::deals((int) $company->id)->isEmpty())->toBeTrue();
    $this->actingAs(v305Actor())->from(route('proposals.show', $p))->post(route('proposals.deal-link-v305', $p), ['deal_external_id' => (string) $deal->hubspot_id, 'confirm_link' => '1'])->assertSessionHasErrors('deal_lookup');
    expect($p->refresh()->hubspot_deal_id)->toBeNull();
    DB::table('hubspot_company_deal')->where('hubspot_company_id', $company->id)->update(['is_primary' => false]);
    $this->post(route('proposals.deal-link-v305', $p), ['deal_external_id' => (string) $deal->hubspot_id, 'confirm_link' => '1'])->assertSessionHasErrors('deal_lookup');
    expect($p->refresh()->hubspot_deal_id)->toBeNull();
    Http::assertNothingSent();
});

it('aceita link da conta correta e protege a operação por perfil e confirmação', function (): void {
    [$p, $company, $deal] = v305Fixture();
    $url = 'https://app.hubspot.com/contacts/21358298/record/0-3/'.$deal->hubspot_id.'?foo=bar';
    $this->actingAs(v305Actor(false))->post(route('proposals.deal-link-v305', $p), ['deal_lookup' => $url, 'confirm_link' => '1'])->assertForbidden();
    $this->actingAs(v305Actor())->post(route('proposals.deal-link-v305', $p), ['deal_lookup' => $url])->assertSessionHasErrors('confirm_link');
    $this->post(route('proposals.deal-link-v305', $p), ['deal_lookup' => str_replace('21358298', '999999', $url), 'confirm_link' => '1'])->assertSessionHasErrors('deal_lookup');
    $this->post(route('proposals.deal-link-v305', $p), ['deal_lookup' => $url, 'confirm_link' => '1'])->assertRedirect(route('proposals.show', $p));
    expect((int) $p->refresh()->hubspot_deal_id)->toBe((int) $deal->id);
    Http::assertNothingSent();
});

it('recupera as evidências já gravadas de envio e aceite de todas as versões sem inventar registro', function (): void {
    $actor = v305Actor();
    [$p] = v305Fixture();
    $this->actingAs($actor)->post(route('proposals.status', $p), ['status' => 'sent', 'evidence' => 'Enviei para Michelle no WhatsApp e por e-mail.'])->assertRedirect();
    $revision = app(ProposalWorkflow::class)->createRevision($actor, $p->refresh());
    $revision->forceFill(['status' => 'issued'])->save();
    $this->post(route('proposals.status', $revision), ['status' => 'sent', 'evidence' => 'Revisão enviada para a cliente.'])->assertRedirect();
    $this->get(route('proposals.show', $revision))->assertOk()->assertSee('Histórico de andamentos')->assertSee('Enviei para Michelle no WhatsApp e por e-mail.')->assertSee('Revisão enviada para a cliente.')->assertSee('Comercial V305')->assertSee('Original')->assertSee('REV1');
    expect(ProposalActivityV305::history([(int) $p->id, (int) $revision->id]))->toHaveCount(2);
    $this->post(route('proposals.status', $revision), ['status' => 'accepted', 'accepted_services' => ['ACOMPANHAMENTO'], 'evidence' => 'Cliente confirmou aceite do acompanhamento.'])->assertRedirect();
    $this->get(route('proposals.show', $revision))->assertOk()->assertSee('Cliente confirmou aceite do acompanhamento.')->assertSee('Serviços aceitos: Acompanhamento');
    expect($p->refresh()->status)->toBe('sent')->and($revision->refresh()->status)->toBe('accepted');
});
