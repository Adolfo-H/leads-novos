<?php

// EC_EXCLUSIVE_NO_HUBSPOT_V3014

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalCrmDecisionV309;
use App\Services\Proposals\ProposalCrmVisibilityV3010;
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

function v3010Fixture(): EcProposal
{
    $p = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'imported', 'status' => 'imported', 'client_name' => 'Empresa teste V3010', 'service_codes' => ['LICENCIAMENTO'], 'monthly_final' => '333.90']);
    DB::table('ec_proposal_history_metadata')->insert(['proposal_id' => $p->id, 'document_sha256' => hash('sha256', (string) $p->id), 'title' => 'Proposta teste V3010', 'document_name' => 'teste-v3010.pdf', 'services' => '["LICENCIAMENTO"]', 'commercial_status' => 'sent_history', 'extraction_status' => 'extracted', 'crm_match' => 'company_only', 'evidence' => '{}', 'updated_at' => now()]);
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.'discarded', 'metadata' => json_encode(['state' => 'discarded', 'attachments' => []], JSON_THROW_ON_ERROR), 'created_at' => now()]);

    return $p;
}

function v3010Manager(): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $actor;
}

it('preserva o descarte no histórico mas usa categoria exclusiva sem negócio', function (): void {
    $p = v3010Fixture();
    $actor = v3010Manager();
    $this->actingAs($actor)->post(route('proposals.crm-none-v309', $p), ['confirm_no_deal' => '1'])->assertRedirect();
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('discarded');
    $data = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => 'discarded']));
    expect($data['page']->total())->toBe(0)->and($data['counts']['discarded'])->toBe(0)->and($data['counts']['no_hubspot'])->toBe(1);
    $this->get(route('proposals.index', ['hist_status' => 'discarded']))->assertOk()->assertDontSee('Empresa teste V3010');
    $this->get(route('proposals.index', ['hist_status' => 'no_hubspot']))->assertOk()->assertSee('Empresa teste V3010')->assertSee('data-proposal-display-status="no_hubspot"', false);
    expect(ProposalListActionsV308::dealLinks([$p])[$p->id])->toBe([])->and($p->refresh()->status)->toBe('imported');
    Http::assertNothingSent();
});

it('recupera descarte anterior à marcação antiga sem consultar HubSpot', function (): void {
    $p = v3010Fixture();
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCrmDecisionV309::NONE, 'metadata' => '{"previous":{"metadata_match":"company_only"}}', 'created_at' => now()]);
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalCommercialStatusV30::PREFIX.'accepted', 'metadata' => '{}', 'created_at' => now()]);
    $svc = app(ProposalCrmVisibilityV3010::class);
    expect($svc->recover(false)['recovered'])->toBe(1)->and($svc->recover(true)['recovered'])->toBe(1)->and($svc->recover(true)['already'])->toBe(1);
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('discarded');
    expect(ProposalCrmDecisionV309::detail((int) $p->id)['mode'])->toBe('none')->and($p->refresh()->status)->toBe('imported')->and((string) $p->monthly_final)->toBe('333.90');
    Http::assertNothingSent();
});

it('preserva aceite formal e evita arquivar automaticamente', function (): void {
    $p = v3010Fixture();
    $p->forceFill(['status' => 'accepted'])->save();
    $this->actingAs(v3010Manager())->post(route('proposals.crm-none-v309', $p), ['confirm_no_deal' => '1'])->assertRedirect();
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'accepted'))->toBe('accepted')->and(ProposalListActionsV308::archived($p))->toBeFalse();
    $data = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas'));
    expect($data['counts']['total'])->toBe(1)->and($data['counts']['accepted'])->toBe(0)->and($data['counts']['no_hubspot'])->toBe(1);
});
