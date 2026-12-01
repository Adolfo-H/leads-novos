<?php

// EC_CRM_LABEL_V3011
// EC_CRM_CONFIRMATION_V3012

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalCrmDecisionV309;
use App\Services\Proposals\ProposalCrmLinkLabelV3011;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('classifica o vínculo sem transformar vários negócios em outra situação', function (): void {
    foreach ([
        ['automatic', true, false, 'pending'],
        ['automatic', true, true, 'pending'],
        ['linked', true, true, 'linked'],
        ['linked', false, false, 'pending'],
        ['automatic', false, true, 'pending'],
        ['automatic', false, false, 'unlinked'],
        ['none', true, true, 'none'],
        ['none', false, false, 'none'],
    ] as [$mode, $hasLinks, $candidate, $expected]) {
        expect(ProposalCrmLinkLabelV3011::state($mode, $hasLinks, $candidate))->toBe($expected);
    }
    $links = [
        ['name' => 'Negócio A', 'source' => 'Anexo correspondente', 'stage' => 'Oportunidade Futura'],
        ['name' => 'Negócio B', 'source' => 'Anexo correspondente', 'stage' => 'Oportunidade Futura'],
        ['name' => 'Negócio C', 'source' => 'Anexo correspondente', 'stage' => 'Oportunidade Futura'],
    ];
    $html = view('proposals.crm-row-status-v309', ['crmContext3012' => ['state' => ProposalCrmLinkLabelV3011::state('automatic', false, $links !== [])]])->render();
    expect($html)->toContain('Aguardando vínculo')->toContain('data-crm-link-state="pending"')->not->toContain('Múltiplos negócios')->not->toContain('Negócio A');
});

it('mostra os quatro estados nas listas de gestor e vendedor sem alterar a situação comercial', function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['services.hubspot.portal_id' => '21358298']);
    $company = HubSpotCompany::query()->create(['hubspot_id' => '931101', 'name' => 'Empresa V3011']);
    $proposals = [];
    foreach (['linked', 'pending', 'unlinked', 'none'] as $state) {
        $proposals[$state] = EcProposal::query()->create([
            'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'sent',
            'client_name' => 'Teste V3011 '.$state, 'service_codes' => ['LICENCIAMENTO'],
            'hubspot_company_id' => $state === 'pending' ? $company->id : null,
        ]);
    }
    $linked = $proposals['linked'];
    DB::table('ec_proposal_events')->insert([
        'proposal_id' => $linked->id, 'event' => ProposalCommercialStatusV30::PREFIX.'waiting',
        'metadata' => json_encode(['state' => 'waiting', 'attachments' => [
            ['deal_id' => '931102', 'deal_name' => 'Negócio A', 'stage' => '13185626'],
            ['deal_id' => '931103', 'deal_name' => 'Negócio B', 'stage' => '13185626'],
            ['deal_id' => '931104', 'deal_name' => 'Negócio C', 'stage' => '13185626'],
        ]], JSON_THROW_ON_ERROR), 'created_at' => now(),
    ]);
    $none = $proposals['none'];
    $manager = User::factory()->create(['email_verified_at' => now()]);
    $manager->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();
    app(ProposalCrmDecisionV309::class)->markNone($manager, $none);
    $confirmedDeal = HubSpotDeal::query()->create(['hubspot_id' => '931105', 'name' => 'Negócio confirmado', 'stage_id' => '13185626', 'stage_label' => 'Oportunidade Futura', 'pipeline_id' => 'default']);
    DB::table('hubspot_company_deal')->insert(['hubspot_company_id' => $company->id, 'hubspot_deal_id' => $confirmedDeal->id, 'is_primary' => true]);
    $confirmed = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'sent', 'client_name' => 'Teste V3012 confirmado', 'service_codes' => ['LICENCIAMENTO'], 'hubspot_company_id' => $company->id]);
    $this->actingAs($manager)->post(route('proposals.deal-link-v305', $confirmed), ['deal_external_id' => '931105', 'confirm_link' => '1'])->assertRedirect();
    $seller = User::factory()->create(['email_verified_at' => now()]);
    $seller->forceFill(['commercial_role' => User::ROLE_SELLER])->save();
    foreach ([$manager, $seller] as $actor) {
        $response = $this->actingAs($actor)->get(route('proposals.index'))->assertOk();
        foreach (ProposalCrmLinkLabelV3011::LABELS as $state => $label) {
            $response->assertSee('data-crm-link-state="'.$state.'"', false)->assertSee($label);
        }
        $response->assertSee('Em espera')->assertDontSee('Múltiplos negócios');
        $response->assertSee('/record/0-3/931102')->assertSee('/record/0-3/931103')->assertSee('/record/0-3/931104');
    }
    expect(ProposalListActionsV308::dealLinks([$linked])[$linked->id])->toHaveCount(3)
        ->and($linked->refresh()->status)->toBe('sent')
        ->and(ProposalCommercialStatusV30::effective((int) $linked->id, 'sent'))->toBe('waiting')
        ->and($none->refresh()->status)->toBe('sent');
    Http::assertNothingSent();
});
