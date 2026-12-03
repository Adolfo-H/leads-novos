<?php

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalListActionsV308;
use App\Services\Proposals\ProposalListPerformanceV3020;
use App\Services\Proposals\ProposalRevisionListV304;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function v3020Proposal(string $status, ?int $parent = null, int $revision = 0): EcProposal
{
    return EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => $status,
        'client_name' => 'Proposta performance V3020', 'service_codes' => ['LICENCIAMENTO'],
        'parent_id' => $parent, 'revision' => $revision,
    ]);
}

function v3020Event(EcProposal $proposal, string $event): void
{
    DB::table('ec_proposal_events')->insert([
        'proposal_id' => $proposal->id, 'event' => $event,
        'metadata' => '{}', 'created_at' => now('UTC'),
    ]);
}

function v3020Actor(bool $manager): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $user;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('reune todos os indicadores em uma unica consulta sem mudar os resultados', function (): void {
    $original = v3020Proposal('issued');
    v3020Proposal('issued', (int) $original->id, 1);
    v3020Proposal('draft', (int) $original->id, 2);
    v3020Proposal('draft');
    v3020Proposal('sent');
    v3020Proposal('accepted');
    v3020Proposal('generation_failed');
    v3020Proposal('partially_accepted');
    foreach (['accepted', 'declined', 'presented', 'waiting', 'discarded', 'out_of_focus'] as $state) {
        v3020Event(v3020Proposal('issued'), ProposalCommercialStatusV30::PREFIX.$state);
    }
    $manual = v3020Proposal('issued');
    v3020Event($manual, ProposalCommercialStatusV30::PREFIX.'accepted');
    v3020Event($manual, 'proposal_individual_v3018_declined');
    $none = v3020Proposal('accepted');
    v3020Event($none, 'proposal_no_hubspot_deal_v309');
    $archived = v3020Proposal('issued');
    v3020Event($archived, 'proposal_list_archived_v308');

    $projection = ProposalCommercialStatusV30::displaySql();
    $families = DB::table('ec_proposals')->whereRaw(ProposalRevisionListV304::currentSql());
    $base = (clone $families)->whereRaw(ProposalListActionsV308::activeSql());
    $expected = [
        'total' => (clone $base)->count(),
        'archived' => (clone $families)->whereRaw(ProposalListActionsV308::archivedSql())->count(),
        'draft' => (clone $base)->whereRaw($projection." = 'draft'")->count(),
        'sent' => (clone $base)->whereRaw($projection." IN ('imported','issued','sent')")->count(),
    ];
    foreach (['accepted', 'declined', 'presented', 'waiting', 'discarded', 'out_of_focus', 'partially_accepted', 'no_hubspot'] as $key) {
        $expected[$key] = (clone $base)->whereRaw($projection.' = ?', [$key])->count();
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $actual = ProposalListPerformanceV3020::counts(true);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect($queries)->toHaveCount(1)->and($actual)->toBe($expected);
    expect($actual['accepted'])->toBe(2)->and($actual['declined'])->toBe(2)
        ->and($actual['archived'])->toBe(1)->and($actual['no_hubspot'])->toBe(1);
    $native = ProposalListPerformanceV3020::counts(false);
    expect($native['issued'])->toBe($actual['sent'])->and($native['total'])->toBe($actual['total']);
    $result = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'declined']));
    expect($result['counts'])->toBe($actual)->and($result['page']->total())->toBe(2);
});

it('carrega somente a listagem correspondente ao perfil do usuario', function (): void {
    v3020Proposal('issued');
    $this->actingAs(v3020Actor(true))->get(route('proposals.index'))->assertOk()
        ->assertViewHas('histData')->assertViewMissing('list');
    $this->actingAs(v3020Actor(false))->get(route('proposals.index'))->assertOk()
        ->assertViewHas('list')->assertViewMissing('histData');
    Http::assertNothingSent();
});

it('possui os indices de eventos e revisoes no banco de testes', function (): void {
    expect(Schema::hasIndex('ec_proposal_events', 'ec_prop_event_latest_v3020'))->toBeTrue()
        ->and(Schema::hasIndex('ec_proposal_events', 'ec_prop_event_type_v3020'))->toBeTrue()
        ->and(Schema::hasIndex('ec_proposals', 'ec_prop_revision_v3020'))->toBeTrue();
});
