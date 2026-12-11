<?php

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\NegotiatedProposalTerms as Terms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../tools/proposals/negotiated_history.php';

function ecNegotiatedFixtureTerms(): array
{
    return [
        'version' => 1, 'document_sha256' => hash('sha256', 'synthetic PDF bytes'),
        'title' => 'Proposta EC 2026 2000 REV2', 'historic_year' => 2026, 'historic_number' => '2000', 'revision_label' => 'REV2', 'service' => 'LICENCIAMENTO',
        'client' => 'Cliente documental fictício', 'scope' => 'Todas as unidades', 'contact' => 'Contato Teste', 'recipient_email' => 'cliente@example.test', 'responsible_name' => 'Comercial Teste', 'responsible_email' => 'comercial@example.test',
        'issued_on' => '2026-12-10', 'reference_from' => '2025-07-17', 'reference_to' => '2026-07-17', 'annual_quantity' => 12000, 'monthly_quantity' => 1000,
        'monthly_cents' => 123456, 'setup_cents' => 234567, 'total_cents' => 604935, 'payment_days' => 10, 'validity_days' => 30,
        'tax_note' => 'Preço final sem gross-up adicional.', 'payment_note' => 'Outubro a dezembro pagos em dezembro; depois mensal.', 'after_note' => 'Condições posteriores serão formalizadas.', 'dependency_note' => 'Sem mensalidade de licenciamento em outubro.', 'prior_documents' => ['Original EC 2000', 'REV1'],
        'schedule' => [
            ['competence' => '2026-10', 'kind' => 'implantation', 'cents' => 234567, 'payment_month' => '2026-12'],
            ['competence' => '2026-11', 'kind' => 'monthly', 'cents' => 123456, 'payment_month' => '2026-12'],
            ['competence' => '2026-12', 'kind' => 'monthly', 'cents' => 123456, 'payment_month' => '2026-12'],
            ['competence' => '2027-01', 'kind' => 'monthly', 'cents' => 123456, 'payment_month' => '2027-01'],
        ],
    ];
}

function ecNegotiatedFixture(User $actor): array
{
    Storage::fake('local');
    $terms = ecNegotiatedFixtureTerms();
    $proposal = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => 'imported', 'status' => 'imported', 'client_name' => 'Alias cadastral fictício', 'service_codes' => ['LICENCIAMENTO'], 'created_by' => $actor->id, 'updated_by' => $actor->id]);
    $path = 'proposals/'.$proposal->public_id.'/original.pdf';
    Storage::disk('local')->put($path, 'synthetic PDF bytes');
    DB::table('ec_proposal_documents')->insert(['proposal_id' => $proposal->id, 'kind' => 'historical_pdf', 'service' => 'LICENCIAMENTO', 'storage_path' => $path, 'original_name' => 'original.pdf', 'sha256' => $terms['document_sha256'], 'bytes' => strlen('synthetic PDF bytes'), 'mime' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]);
    $records = [['proposal_id' => (int) $proposal->id, 'terms' => $terms]];

    return [$proposal, $records, $path];
}

it('separates payment months from competencies and computes the reviewed schedule in integer cents', function (): void {
    $terms = Terms::validate(ecNegotiatedFixtureTerms());
    expect($terms['first_monthly'])->toBe('2026-11')->and($terms['last_monthly'])->toBe('2027-01')
        ->and($terms['payment_totals'])->toBe(['2026-12' => 481479, '2027-01' => 123456])
        ->and(Terms::decimal($terms['total_cents']))->toBe('6049.35');
});

it('rejects an inconsistent agreement without estimating a price', function (string $case): void {
    $terms = ecNegotiatedFixtureTerms();
    if ($case === 'total') {
        $terms['total_cents']++;
    } elseif ($case === 'duplicate') {
        $terms['schedule'][] = $terms['schedule'][1];
        $terms['total_cents'] += 123456;
    } elseif ($case === 'setup') {
        $terms['setup_cents'] = null;
    } elseif ($case === 'date') {
        $terms['issued_on'] = '2026-02-30';
    } elseif ($case === 'payment') {
        $terms['schedule'][0]['payment_month'] = '2026-13';
    } else {
        $terms['schedule'][1]['cents']++;
        $terms['total_cents']++;
    }
    expect(fn () => Terms::validate($terms))->toThrow(InvalidArgumentException::class);
})->with(['total', 'duplicate', 'setup', 'date', 'payment', 'monthly']);

it('applies reviewed terms only to the verified historical metadata and renders the actual payment schedule', function (): void {
    $manager = User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
    [$proposal, $records] = ecNegotiatedFixture($manager);
    $before = $proposal->refresh()->getAttributes();
    $numbering = DB::table('ec_proposal_numbering')->first();
    $plan = DB::transaction(fn () => agreementPlan($records));
    expect(DB::table('ec_proposal_history_metadata')->where('proposal_id', $proposal->id)->exists())->toBeFalse();
    $result = DB::transaction(fn () => agreementApplyPlan(agreementPlan($records)));
    expect($result['count'])->toBe(1)->and($proposal->refresh()->getAttributes())->toBe($before)
        ->and((array) DB::table('ec_proposal_numbering')->first())->toBe((array) $numbering)
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    Storage::disk('local')->assertExists(agreementBackupPath($result['batch']));
    expect(DB::transaction(fn () => agreementPlan($records))[(int) $proposal->id]['same'])->toBeTrue();
    expect($plan[(int) $proposal->id]['before'])->toBeNull();
    $this->actingAs($manager)->get(route('proposals.index'))->assertOk()->assertSee('R$ 1.234,56/mês')->assertSee('Cliente documental fictício')->assertSee('Condição comercial negociada');
    $this->get(route('proposals.show', $proposal))->assertOk()->assertSee('R$ 4.814,79')->assertSee('R$ 6.049,35')->assertSee('Condições comerciais e fluxo de pagamento')->assertSee('11/2026')->assertSee('10/12/2026')->assertSee('Alias cadastral fictício')->assertSee('Sem mensalidade de licenciamento em outubro.');
});

it('refuses mismatching original bytes without changing the historical metadata', function (): void {
    $manager = User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
    [$proposal, $records, $path] = ecNegotiatedFixture($manager);
    Storage::disk('local')->put($path, 'different bytes');
    expect(fn () => DB::transaction(fn () => agreementPlan($records)))->toThrow(RuntimeException::class);
    expect(DB::table('ec_proposal_history_metadata')->where('proposal_id', $proposal->id)->exists())->toBeFalse();
});

it('does not trust a reviewed schedule tied to a different document hash', function (): void {
    $record = ecNegotiatedFixtureTerms();
    expect(Terms::read([Terms::KEY => $record], str_repeat('a', 64)))->toBeNull();
});

it('rejects missing required agreement fields before reading or applying the terms', function (string $field): void {
    $terms = ecNegotiatedFixtureTerms();
    unset($terms[$field]);

    expect(fn () => Terms::validate($terms))->toThrow(InvalidArgumentException::class)
        ->and(Terms::read([Terms::KEY => $terms], hash('sha256', 'synthetic PDF bytes')))->toBeNull();
})->with([
    'version',
    'document_sha256',
    'title',
    'historic_number',
    'revision_label',
    'service',
    'client',
    'scope',
    'contact',
    'recipient_email',
    'responsible_name',
    'responsible_email',
    'issued_on',
    'reference_from',
    'reference_to',
    'tax_note',
    'payment_note',
    'after_note',
    'dependency_note',
    'historic_year',
    'annual_quantity',
    'monthly_quantity',
    'payment_days',
    'validity_days',
    'monthly_cents',
    'total_cents',
    'prior_documents',
    'schedule',
]);
