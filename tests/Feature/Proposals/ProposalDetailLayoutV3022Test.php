<?php

use App\Models\EcProposal;
use App\Models\User;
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

function v3022Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

function v3022Record(bool $historical): EcProposal
{
    $proposal = EcProposal::query()->create([
        'public_id' => (string) Str::uuid(),
        'origin' => $historical ? 'imported' : 'new',
        'status' => $historical ? 'imported' : 'issued',
        'client_name' => $historical ? 'Histórico V3022' : 'Nova V3022',
        'client_contact' => 'Contato teste',
        'service_codes' => ['LICENCIAMENTO'],
        'proposal_numbers' => $historical ? null : ['LICENCIAMENTO' => 1059],
        'issued_on' => '2026-11-30',
        'price_date' => '2026-11-30',
        'monthly_final' => $historical ? '320.48' : '636.00',
        'one_time_final' => '3000.00',
        'recurring_total' => 1995,
        'price_snapshot' => ['items' => ['LICENCIAMENTO' => ['quantity' => 166, 'monthly' => '636.00', 'net' => '564.45', 'tax_total' => '71.55', 'implementation' => '3000.00', 'tiers' => []]]],
    ]);
    $filename = $historical ? 'original-v3022.pdf' : 'emitida-v3022.pdf';
    $bytes = '%PDF-1.4 '.$filename;
    $path = 'proposals/v3022/'.$filename;
    Storage::disk('local')->put($path, $bytes);
    $proposal->documents()->create([
        'kind' => $historical ? 'historical_pdf' : 'proposal_pdf',
        'service' => 'LICENCIAMENTO',
        'storage_path' => $path,
        'original_name' => $filename,
        'mime' => 'application/pdf',
        'sha256' => hash('sha256', $bytes),
        'bytes' => strlen($bytes),
    ]);
    if ($historical) {
        DB::table('ec_proposal_history_metadata')->insert([
            'proposal_id' => $proposal->id,
            'document_sha256' => hash('sha256', $bytes),
            'title' => 'PROPOSTA COMERCIAL EC 2025 415',
            'document_name' => $filename,
            'historic_year' => 2025,
            'historic_number' => '415',
            'issued_on' => '2025-08-27',
            'services' => '["LICENCIAMENTO"]',
            'commercial_status' => 'sent_history',
            'extraction_status' => 'extracted',
            'crm_match' => 'company_only',
            'monthly_amount' => '320.48',
            'one_time_amount' => '3000.00',
            'evidence' => json_encode(['finance_v2' => ['base_quantity' => 166, 'annual_quantity' => 1995, 'implantation_amount' => '3000.00', 'conditions' => ['teste' => '30 dias de teste']]], JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }
    DB::table('ec_proposal_events')->insert([
        'proposal_id' => $proposal->id,
        'event' => 'status_sent',
        'metadata' => json_encode(['evidence' => 'Enviada pelo WhatsApp, V3022.'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);

    return $proposal;
}

it('padroniza as seções e conserva os arquivos e valores de ambas as origens', function (): void {
    $actor = v3022Actor();
    foreach ([false, true] as $historical) {
        $proposal = v3022Record($historical);
        $before = $proposal->refresh()->getAttributes();
        $html = $this->actingAs($actor)->get(route('proposals.show', $proposal));
        $html->assertOk()
            ->assertSee('data-proposal-detail-v3022="'.($historical ? 'historical' : 'native').'"', false)
            ->assertSeeInOrder(['id="ec-detail-overview"', 'id="ec-detail-info"', 'id="ec-detail-calc"', 'id="ec-detail-terms"', 'id="ec-detail-docs"', 'id="ec-detail-crm"', 'id="ec-activity-v305"'], false)
            ->assertSee('Situação individual da proposta')
            ->assertSee('Histórico de andamentos')
            ->assertSee('Enviada pelo WhatsApp, V3022.')
            ->assertSee($historical ? 'R$ 320,48' : 'R$ 636,00')
            ->assertSee($historical ? 'original-v3022.pdf' : 'emitida-v3022.pdf')
            ->assertSee('name="individual_state"', false);
        expect($proposal->refresh()->getAttributes())->toBe($before);
        if ($historical) {
            $html->assertDontSee('Criar revisão (mesmo número, REV)');
        } else {
            $html->assertSee('Criar revisão (mesmo número, REV)')->assertSee('Registrar andamento');
        }
    }
    expect(DB::table('ec_proposal_events')->count())->toBe(2);
    Http::assertNothingSent();
});

it('mostra a situação individual no cabeçalho e mantém a decisão exclusiva da versão', function (): void {
    $proposal = v3022Record(true);
    $actor = v3022Actor();
    $this->actingAs($actor)->post(route('proposals.individual-status-v3018', $proposal), [
        'individual_state' => 'declined',
        'individual_reason' => 'Cliente recusou o serviço desta proposta.',
    ])->assertRedirect(route('proposals.show', $proposal));
    $this->get(route('proposals.show', $proposal))->assertOk()
        ->assertSee('data-detail-status="declined"', false)
        ->assertSee('ecpd-status-negative')
        ->assertSee('Recusada')
        ->assertSee('Cliente recusou o serviço desta proposta.');
    expect($proposal->refresh()->status)->toBe('imported')->and((string) $proposal->monthly_final)->toBe('320.48');
    Http::assertNothingSent();
});

it('não mostra controles de gestão para vendedor sem permissão', function (): void {
    $proposal = v3022Record(false);
    $this->actingAs(v3022Actor(false))->get(route('proposals.show', $proposal))->assertOk()
        ->assertSee('data-proposal-detail-v3022="native"', false)
        ->assertSee('R$ 636,00')
        ->assertDontSee('Salvar situação individual')
        ->assertDontSee('Criar revisão (mesmo número, REV)')
        ->assertDontSee('Registrar situação');
    Http::assertNothingSent();
});
