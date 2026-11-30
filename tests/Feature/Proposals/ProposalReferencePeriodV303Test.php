<?php

// EC_PERIOD_REFERENCE_V30_3

use App\Models\User;
use App\Services\Proposals\ProposalWorkflow;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('salva 1600 notas com periodo recorrente automatico sem reservar numero', function (): void {
    Storage::fake('local');
    $this->seed(EcProposalCatalogSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();
    $workflow = app(ProposalWorkflow::class);
    $data = [
        'client_name' => 'Cliente teste', 'service_codes' => ['ACOMPANHAMENTO'],
        'price_date' => '2026-11-30', 'recurring_total' => 1600,
        'license_status' => 'ATIVO', 'recurring_from' => null, 'recurring_to' => null,
    ];
    $draft = $workflow->saveDraft($user, $data);
    expect($draft->recurring_from?->format('Y-m-d'))->toBe('2025-11-01')
        ->and($draft->recurring_to?->format('Y-m-d'))->toBe('2026-10-31')
        ->and((string) $draft->monthly_final)->toBe('636.00')
        ->and($draft->proposal_numbers)->toBeNull()
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    $this->actingAs($user)->get(route('proposals.show', $draft))->assertOk()
        ->assertSee('01/11/2025')->assertSee('31/10/2026')->assertDontSee('Duplicar como novo');
    $this->get(route('proposals.edit', $draft))->assertOk()->assertSee('Período recorrente — início (opcional)');
    $edited = $workflow->saveDraft($user, array_replace($data, ['recurring_from' => '2025-10-15', 'recurring_to' => '2026-10-14']), $draft);
    expect($edited->recurring_from?->format('Y-m-d'))->toBe('2025-10-15')
        ->and($edited->recurring_to?->format('Y-m-d'))->toBe('2026-10-14')
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
});

it('usa os doze meses completos inclusive na virada do ano', function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    $user = User::factory()->create();
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();
    $workflow = app(ProposalWorkflow::class);
    // Draft without volume remains incomplete: no inferred period or financial calculation.
    $draft = $workflow->saveDraft($user, ['client_name' => 'Cliente teste', 'service_codes' => ['ACOMPANHAMENTO'], 'price_date' => '2027-01-01', 'license_status' => 'ATIVO']);
    expect($draft->recurring_from)->toBeNull()->and($draft->recurring_to)->toBeNull()->and($draft->monthly_final)->toBeNull();
    $data = ['client_name' => 'Cliente teste', 'service_codes' => ['ACOMPANHAMENTO'], 'price_date' => '2027-01-01', 'license_status' => 'ATIVO', 'recurring_total' => 1600];
    $updated = $workflow->saveDraft($user, $data, $draft);
    expect($updated->recurring_from?->format('Y-m-d'))->toBe('2026-01-01')->and($updated->recurring_to?->format('Y-m-d'))->toBe('2026-12-31');
});
