<?php

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\ProposalCrmPlanV3027;
use App\Services\Proposals\ProposalSplitV3028;
use App\Services\Proposals\ProposalWorkflow;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    Http::preventStrayRequests();
    Mail::fake();
    Storage::fake('local');
});

function v3028Actor(string $role = User::ROLE_MANAGER): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $role])->save();

    return $actor;
}

/** @param list<string> $codes */
function v3028Draft(User $actor, array $codes = ['LICENCIAMENTO', 'ACOMPANHAMENTO']): EcProposal
{
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => '13028', 'name' => 'CLIENTE DEMONSTRATIVO V3028']);
    $draft = app(ProposalWorkflow::class)->saveDraft($actor, [
        'client_name' => 'CLIENTE DEMONSTRATIVO V3028', 'client_contact' => 'Contato teste', 'client_email' => 'teste@example.com',
        'hubspot_company_id' => $mirror->id, 'service_codes' => $codes, 'price_date' => '2026-11-23',
        'recurring_total' => 3265, 'retro_total' => 1600, 'retro_from' => '2024-01-01', 'retro_to' => '2024-12-31',
        'dfe_cnpj_count' => 3, 'dfe_total' => 790, 'nfse_cnpj_count' => 3, 'nfse_total' => 123,
        'license_status' => 'NAO_ATIVO', 'validity_days' => 30, 'payment_days' => 10,
        'license_setup_waived' => true, 'license_setup_reason' => 'Reativação', 'crm_publish' => true,
    ]);
    Storage::disk('local')->put('proposals/test-logo-v3028.png', 'logo simulado, não renderizado');
    $draft->forceFill(['client_logo_path' => 'proposals/test-logo-v3028.png'])->save();

    return $draft;
}

it('separa licenciamento e acompanhamento, preserva total, isenção, cliente, logo e ids próprios sem reservar números', function (): void {
    $actor = v3028Actor();
    $draft = v3028Draft($actor);
    $original = $draft->price_snapshot;
    $counter = DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number');
    $this->actingAs($actor)->get(route('proposals.show', $draft))->assertOk()->assertSee('Emitir propostas separadas por serviço');
    [$lic, $acomp] = app(ProposalSplitV3028::class)->prepare($actor, $draft, app(ProposalWorkflow::class));
    expect($lic->id)->toBe($draft->id)->and($lic->service_codes)->toBe(['LICENCIAMENTO'])
        ->and($acomp->service_codes)->toBe(['ACOMPANHAMENTO'])->and($acomp->id)->not->toBe($lic->id)
        ->and($lic->public_id)->not->toBe($acomp->public_id)->and($acomp->parent_id)->toBeNull()
        ->and($lic->monthly_final)->toBe($original['items']['LICENCIAMENTO']['monthly'])->and($acomp->monthly_final)->toBe($original['items']['ACOMPANHAMENTO']['monthly'])
        ->and($lic->one_time_final)->toBe('0.00')->and($acomp->one_time_final)->toBe('0.00')
        ->and($lic->license_setup_waived)->toBeTrue()->and($acomp->license_setup_waived)->toBeFalse()
        ->and($acomp->license_setup_reason)->toBeNull()->and($acomp->license_status)->toBe('SERA_CONTRATADO_NESTE_PEDIDO')
        ->and($lic->crm_publish)->toBeTrue()->and($acomp->crm_publish)->toBeTrue()
        ->and($acomp->client_logo_path)->toBe($lic->client_logo_path)->and($acomp->hubspot_company_id)->toBe($lic->hubspot_company_id)
        ->and($lic->hubspot_deal_id)->toBeNull()->and($acomp->hubspot_deal_id)->toBeNull()
        ->and($lic->proposal_numbers)->toBeNull()->and($acomp->proposal_numbers)->toBeNull()
        ->and(EcProposal::query()->count())->toBe(2)
        ->and(DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number'))->toBe($counter)
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    expect(ProposalSplitV3028::relatedLicense($acomp)?->id)->toBe($lic->id);
    expect(fn () => ProposalSplitV3028::reference($acomp))->toThrow(ValidationException::class);
    expect(fn () => app(ProposalSplitV3028::class)->prepare($actor, $draft, app(ProposalWorkflow::class)))->toThrow(ValidationException::class);
    $this->get(route('proposals.show', $lic))->assertOk()->assertSee('Propostas do mesmo pedido (2)')->assertSee(route('proposals.show', $acomp));
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

it('separa todos os cinco serviços sem transferir implantação ou valores retroativos entre eles', function (): void {
    $actor = v3028Actor();
    $draft = v3028Draft($actor, ['LICENCIAMENTO', 'ACOMPANHAMENTO', 'RETROATIVAS', 'DFE', 'NFSE']);
    $combined = $draft->price_snapshot;
    $members = app(ProposalSplitV3028::class)->prepare($actor, $draft, app(ProposalWorkflow::class));
    expect($members)->toHaveCount(5);
    foreach ($members as $member) {
        $code = $member->service_codes[0];
        expect($member->service_codes)->toHaveCount(1)->and($member->parent_id)->toBeNull()
            ->and($member->price_snapshot['items'])->toHaveCount(1);
        expect(ProposalCrmPlanV3027::cents($member->monthly_final))->toBe(ProposalCrmPlanV3027::cents($combined['items'][$code]['monthly']));
        expect(ProposalCrmPlanV3027::cents($member->one_time_final))->toBe(ProposalCrmPlanV3027::cents($combined['items'][$code]['one_time']) + ProposalCrmPlanV3027::cents($combined['items'][$code]['implementation']));
    }
    expect(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    Http::assertNothingSent();
});

it('bloqueia divisão com negócio escolhido ou sem permissão e não altera o rascunho', function (): void {
    $actor = v3028Actor();
    $draft = v3028Draft($actor);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '113028', 'name' => 'Negócio existente']);
    $draft->forceFill(['hubspot_deal_id' => $deal->id])->save();
    $this->actingAs($actor)->post(route('proposals.issue', $draft), ['confirm_issue' => '1'])->assertSessionHasErrors('hubspot_deal_id');
    $this->actingAs(v3028Actor(User::ROLE_SELLER))->post(route('proposals.issue', $draft), ['confirm_issue' => '1'])->assertForbidden();
    expect(EcProposal::query()->count())->toBe(1)->and($draft->refresh()->service_codes)->toBe(['LICENCIAMENTO', 'ACOMPANHAMENTO'])->and($draft->hubspot_deal_id)->toBe($deal->id);
    Http::assertNothingSent();
});

it('mantém a referência real de licenciamento em vez de declarar contrato ativo, com planos de CRM independentes', function (): void {
    $actor = v3028Actor();
    [$lic, $acomp] = app(ProposalSplitV3028::class)->prepare($actor, v3028Draft($actor), app(ProposalWorkflow::class));
    $lic->forceFill(['status' => 'issued', 'issued_on' => '2026-12-04', 'proposal_numbers' => ['LICENCIAMENTO' => 1060]])->save();
    $ref = ProposalSplitV3028::reference($acomp);
    expect($ref)->toBe('PROPOSTA_COMERCIAL_EC_2026_1060_LICENCIAMENTO');
    // Simulate the frozen issued snapshot; no real PDFs or remote objects in this test.
    $quote = $acomp->price_snapshot;
    $quote['related_license_reference'] = $ref;
    $acomp->forceFill(['status' => 'issued', 'issued_on' => '2026-12-04', 'proposal_numbers' => ['ACOMPANHAMENTO' => 1061], 'price_snapshot' => $quote])->save();
    $a = ProposalCrmPlanV3027::build($lic);
    $b = ProposalCrmPlanV3027::build($acomp);
    expect($a['name'])->toContain('EC 2026/1060')->not->toContain('Acompanhamento')->and($b['name'])->toContain('EC 2026/1061')->not->toContain('Licenciamento');
    expect($a['items'])->toHaveCount(1)->and($b['items'])->toHaveCount(1)
        ->and($a['items']['LICENCIAMENTO_monthly']['price'])->toBe($lic->monthly_final)
        ->and($b['items']['ACOMPANHAMENTO_monthly']['price'])->toBe($acomp->monthly_final)
        ->and($a['items']['LICENCIAMENTO_monthly']['hs_sku'])->not->toBe($b['items']['ACOMPANHAMENTO_monthly']['hs_sku'])
        ->and($b['description'])->toContain($ref);
    Http::assertNothingSent();
});

it('não permite inventar licença relacionada por um parâmetro HTTP ou mudar o escopo de um membro', function (): void {
    $actor = v3028Actor();
    $values = ['client_name' => 'Teste isolado', 'service_codes' => ['ACOMPANHAMENTO'], 'price_date' => '2026-11-23', 'recurring_total' => 3265, 'license_status' => 'SERA_CONTRATADO_NESTE_PEDIDO', 'validity_days' => 30, 'payment_days' => 10, 'related_license' => true];
    $this->actingAs($actor)->post(route('proposals.store'), $values)->assertSessionHasErrors('prices');
    expect(EcProposal::query()->count())->toBe(0);
    [$lic, $acomp] = app(ProposalSplitV3028::class)->prepare($actor, v3028Draft($actor), app(ProposalWorkflow::class));
    expect(fn () => ProposalSplitV3028::preserveScope($acomp, ['service_codes' => ['DFE']]))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});
