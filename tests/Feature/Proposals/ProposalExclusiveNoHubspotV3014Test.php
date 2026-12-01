<?php

// EC_EXCLUSIVE_NO_HUBSPOT_V3014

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

function v3014Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

function v3014Proposal(string $name, string $state, string $origin = 'new', string $formal = 'issued'): EcProposal
{
    $p = EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => $origin, 'status' => $formal,
        'client_name' => $name, 'service_codes' => ['LICENCIAMENTO'], 'monthly_final' => '333.90',
    ]);
    if ($origin === 'imported') {
        DB::table('ec_proposal_history_metadata')->insert([
            'proposal_id' => $p->id, 'document_sha256' => hash('sha256', 'V3014-'.$p->id),
            'title' => $name, 'document_name' => 'v3014.pdf', 'services' => '["LICENCIAMENTO"]',
            'commercial_status' => 'sent_history', 'extraction_status' => 'extracted',
            'crm_match' => 'company_only', 'monthly_amount' => '333.90', 'evidence' => '{}', 'updated_at' => now(),
        ]);
    }
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.$state, 'metadata' => json_encode(['state' => $state, 'attachments' => []], JSON_THROW_ON_ERROR), 'created_at' => now()]);

    return $p;
}

it('retira cinco propostas dos indicadores anteriores sem mudar o total nem a evidência salva', function (): void {
    $actor = v3014Actor();
    $proposals = [];
    foreach (['waiting', 'waiting', 'discarded', 'discarded', 'discarded'] as $i => $state) {
        $proposals[] = [$p = v3014Proposal('V3014 ausência '.$i, $state, 'imported', 'imported'), $state];
    }
    v3014Proposal('V3014 permanece em espera', 'waiting');
    v3014Proposal('V3014 permanece descartada', 'discarded');
    $reader = app(HistoricalProposalReadModel::class);
    $before = $reader->listing(Request::create('/propostas'))['counts'];
    expect($before['total'])->toBe(7)->and($before['waiting'])->toBe(3)->and($before['discarded'])->toBe(4)->and($before['no_hubspot'])->toBe(0);
    foreach ($proposals as [$p, $state]) {
        app(ProposalCrmDecisionV309::class)->markNone($actor, $p);
        expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe($state)
            ->and(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'imported'))->toBe('no_hubspot')
            ->and($p->refresh()->status)->toBe('imported')
            ->and((string) $p->monthly_final)->toBe('333.90');
    }
    $after = $reader->listing(Request::create('/propostas', 'GET', ['hist_status' => 'no_hubspot']));
    expect($after['counts']['total'])->toBe(7)->and($after['counts']['waiting'])->toBe(1)
        ->and($after['counts']['discarded'])->toBe(1)->and($after['counts']['no_hubspot'])->toBe(5)->and($after['page']->total())->toBe(5);
    $this->actingAs($actor)->get(route('proposals.index', ['hist_status' => 'no_hubspot']))->assertOk()
        ->assertSee('data-proposal-display-status="no_hubspot"', false)->assertDontSee('data-proposal-display-status="waiting"', false)->assertDontSee('data-proposal-display-status="discarded"', false);
    foreach (['waiting', 'discarded'] as $state) {
        $this->get(route('proposals.index', ['hist_status' => $state]))->assertOk()->assertDontSee('V3014 ausência');
    }
    $this->get(route('proposals.show', $proposals[0][0]))->assertOk()->assertSee('Sem negócio no HubSpot');
    Http::assertNothingSent();
});

it('preserva o aceite formal no banco e separa as listas do gestor e vendedor', function (): void {
    $p = v3014Proposal('V3014 aceite formal', 'accepted', 'new', 'accepted');
    $p->forceFill(['accepted_at' => now('UTC'), 'acceptance_evidence' => 'Aceite formal registrado', 'accepted_services' => ['LICENCIAMENTO']])->save();
    $actor = v3014Actor();
    app(ProposalCrmDecisionV309::class)->markNone($actor, $p);
    $this->actingAs($actor)->get(route('proposals.index', ['hist_status' => 'accepted']))->assertOk()->assertDontSee('V3014 aceite formal');
    $this->actingAs(v3014Actor(false))->get(route('proposals.index', ['status' => 'accepted']))->assertOk()->assertDontSee('V3014 aceite formal');
    $this->get(route('proposals.index', ['status' => 'no_hubspot']))->assertOk()->assertSee('V3014 aceite formal')->assertSee('data-proposal-display-status="no_hubspot"', false);
    expect($p->refresh()->status)->toBe('accepted')->and($p->accepted_at)->not->toBeNull()->and($p->acceptance_evidence)->toBe('Aceite formal registrado')->and($p->accepted_services)->toBe(['LICENCIAMENTO']);
    Http::assertNothingSent();
});

it('permite voltar à categoria do negócio ao confirmar vínculo e mantém arquivadas fora dos indicadores', function (): void {
    $actor = v3014Actor();
    $company = HubSpotCompany::query()->create(['hubspot_id' => '931401', 'name' => 'Empresa teste V3014']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '931402', 'name' => 'Negócio V3014', 'pipeline_id' => 'default', 'stage_id' => 'closedwon', 'stage_label' => 'Negócio fechado']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $company->id, 'hubspot_deal_id' => $deal->id, 'is_primary' => true]);
    $p = v3014Proposal('V3014 revinculação', 'discarded');
    $p->forceFill(['hubspot_company_id' => $company->id])->save();
    app(ProposalCrmDecisionV309::class)->markNone($actor, $p);
    expect(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'issued'))->toBe('no_hubspot');
    $this->actingAs($actor)->post(route('proposals.deal-link-v305', $p), ['deal_external_id' => '931402', 'confirm_link' => '1'])->assertRedirect();
    expect(ProposalCommercialStatusV30::displayEffective((int) $p->id, 'issued'))->toBe('accepted');
    $archived = v3014Proposal('V3014 arquivada', 'waiting');
    app(ProposalCrmDecisionV309::class)->markNone($actor, $archived);
    app(ProposalListActionsV308::class)->setArchived($actor, $archived, true);
    $counts = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas'))['counts'];
    expect($counts['total'])->toBe(1)->and($counts['no_hubspot'])->toBe(0)->and($counts['accepted'])->toBe(1)->and($counts['archived'])->toBe(1);
    Http::assertNothingSent();
});
