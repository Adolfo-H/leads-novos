<?php

// EC_EXCLUSIVE_NO_HUBSPOT_V3014

// EC_NO_HUBSPOT_KPI_V3013

use App\Models\EcProposal;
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

function v3013Actor(bool $manager): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

function v3013Proposal(string $name, string $status = 'issued'): EcProposal
{
    return EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => $status, 'client_name' => $name, 'service_codes' => ['LICENCIAMENTO']]);
}

it('conta ausência confirmada ativa exclusivamente no novo indicador', function (): void {
    $actor = v3013Actor(true);
    $discarded = v3013Proposal('V3013 descarte confirmado');
    DB::table('ec_proposal_events')->insert(['proposal_id' => $discarded->id, 'event' => ProposalCommercialStatusV30::PREFIX.'discarded', 'metadata' => '{"state":"discarded","attachments":[]}', 'created_at' => now()]);
    app(ProposalCrmDecisionV309::class)->markNone($actor, $discarded);
    $absent = v3013Proposal('V3013 ausência confirmada');
    app(ProposalCrmDecisionV309::class)->markNone($actor, $absent);
    $archived = v3013Proposal('V3013 retirada');
    app(ProposalCrmDecisionV309::class)->markNone($actor, $archived);
    app(ProposalListActionsV308::class)->setArchived($actor, $archived, true);
    v3013Proposal('V3013 sem confirmação');
    $pending = v3013Proposal('V3013 vínculo pendente');
    DB::table('ec_proposal_events')->insert(['proposal_id' => $pending->id, 'event' => ProposalCommercialStatusV30::PREFIX.'waiting', 'metadata' => '{"state":"waiting","attachments":[{"deal_id":"931301","deal_name":"Candidato"}]}', 'created_at' => now()]);
    $reader = app(HistoricalProposalReadModel::class);
    $filtered = $reader->listing(Request::create('/propostas', 'GET', ['hist_status' => 'no_hubspot']));
    expect($filtered['counts']['total'])->toBe(4)
        ->and($filtered['counts']['no_hubspot'])->toBe(2)
        ->and($filtered['counts']['discarded'])->toBe(0)
        ->and($filtered['counts']['waiting'])->toBe(1)
        ->and($filtered['counts']['sent'])->toBe(1)
        ->and($filtered['page']->total())->toBe(2)
        ->and(ProposalCommercialStatusV30::effective((int) $discarded->id, 'issued'))->toBe('discarded');
    $this->actingAs($actor)->get(route('proposals.index', ['hist_status' => 'no_hubspot']))->assertOk()
        ->assertSee('Propostas sem negócio no HubSpot')->assertSee('Ausência de negócio confirmada')
        ->assertSee('V3013 descarte confirmado')->assertSee('V3013 ausência confirmada')
        ->assertDontSee('V3013 retirada')->assertDontSee('V3013 sem confirmação')->assertDontSee('V3013 vínculo pendente')
        ->assertSee('Fora de foco')->assertSee('Aceite parcial');
    $this->get(route('proposals.index', ['hist_status' => 'discarded']))->assertOk()->assertDontSee('V3013 descarte confirmado');
    Http::assertNothingSent();
});

it('exibe o novo cartão e filtro também na listagem do vendedor', function (): void {
    $manager = v3013Actor(true);
    $p = v3013Proposal('V3013 proposta sem negócio');
    app(ProposalCrmDecisionV309::class)->markNone($manager, $p);
    v3013Proposal('V3013 não vinculada');
    $this->actingAs(v3013Actor(false))->get(route('proposals.index', ['status' => 'no_hubspot']))->assertOk()
        ->assertSee('Propostas sem negócio no HubSpot')->assertSee('Ausência de negócio confirmada')
        ->assertSee('V3013 proposta sem negócio')->assertDontSee('V3013 não vinculada')
        ->assertSee('Fora de foco')->assertSee('Aceite parcial');
    Http::assertNothingSent();
});
