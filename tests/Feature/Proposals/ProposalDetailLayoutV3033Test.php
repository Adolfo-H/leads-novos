<?php

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
});

function v3033Actor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

function v3033Proposal(string $service = 'LICENCIAMENTO', string $origin = 'new'): EcProposal
{
    $imported = $origin === 'imported';
    $proposal = EcProposal::query()->create([
        'public_id' => (string) Str::uuid(),
        'origin' => $origin,
        'status' => $imported ? 'imported' : 'issued',
        'client_name' => 'Empresa fictícia V3033',
        'client_contact' => 'Contato de teste',
        'service_codes' => [$service],
        'proposal_numbers' => $imported ? null : [$service => $service === 'LICENCIAMENTO' ? 1062 : 1063],
        'issued_on' => '2026-12-04',
        'price_date' => '2026-12-04',
        'monthly_final' => '836.87',
        'one_time_final' => '3347.47',
        'recurring_total' => 4800,
        'price_snapshot' => ['items' => [$service => ['quantity' => 400, 'monthly' => '836.87', 'net' => '742.00', 'tax_total' => '94.87', 'implementation' => '3347.47', 'tiers' => [['min' => 1, 'max' => 150, 'applied' => 150, 'fixed' => '362.72', 'unit' => '0.00', 'subtotal' => '362.72']]]]],
        'payment_days' => 10,
        'validity_days' => 30,
        'crm_publish' => ! $imported,
    ]);
    $filename = 'teste-v3033-'.$proposal->id.'.pdf';
    $bytes = '%PDF-1.4 documento fictício V3033';
    $path = 'proposals/v3033/'.$filename;
    Storage::disk('local')->put($path, $bytes);
    $proposal->documents()->create([
        'kind' => $imported ? 'historical_pdf' : 'proposal_pdf',
        'service' => $service,
        'storage_path' => $path,
        'original_name' => $filename,
        'mime' => 'application/pdf',
        'sha256' => hash('sha256', $bytes),
        'bytes' => strlen($bytes),
    ]);
    if ($imported) {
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

    return $proposal;
}

it('organiza o detalhe nativo sem alterar proposta, valores, documentos ou vínculo', function (): void {
    $actor = v3033Actor();
    $p = v3033Proposal();
    $other = v3033Proposal('ACOMPANHAMENTO');
    $p->forceFill(['split_group_v3028' => $p->id])->save();
    $other->forceFill(['split_group_v3028' => $p->id, 'related_license_v3028' => $p->id])->save();
    config(['proposal_onedrive_v3030.enabled' => true, 'proposal_crm_v3027.attach_pdf' => true]);
    $before = $p->refresh()->getAttributes();
    $events = DB::table('ec_proposal_events')->count();
    $documents = $p->documents()->get()->map(fn ($doc) => $doc->getAttributes())->all();
    $this->actingAs($actor)->get(route('proposals.show', $p))->assertOk()
        ->assertSee('data-detail-layout-v3033="native"', false)
        ->assertSee('ecp-detail-shell-v3033')
        ->assertSee('href="#ecpd-register-v3033"', false)
        ->assertSeeInOrder(['id="ec-detail-overview"', 'id="ec-detail-info"', 'id="ec-detail-calc"', 'id="ec-detail-terms"', 'id="ec-detail-docs"', 'id="ec-detail-crm"', 'id="ec-activity-v305"', 'aria-label="Gestão da proposta"', 'id="ecpd-related-v3033"', 'id="ecpd-register-v3033"'], false)
        ->assertSee('R$ 836,87')->assertSee('R$ 3.347,47')
        ->assertSee('class="ecpd-tier-applied-v3033"', false)
        ->assertSee('Copiar PDF para o OneDrive')
        ->assertSee('Verificar / anexar PDF no HubSpot')
        ->assertSee('Regras de publicação e segurança')
        ->assertSee('name="confirm_publish"', false)
        ->assertSee('name="evidence"', false)
        ->assertSee(route('proposals.show', $other), false);
    expect($p->refresh()->getAttributes())->toBe($before)
        ->and($p->documents()->get()->map(fn ($doc) => $doc->getAttributes())->all())->toBe($documents)
        ->and(DB::table('ec_proposal_events')->count())->toBe($events);
    Http::assertNothingSent();
});

it('mantém a projeção histórica, os dados documentais e as permissões da tela', function (): void {
    $p = v3033Proposal('LICENCIAMENTO', 'imported');
    $before = $p->refresh()->getAttributes();
    $metadata = (array) DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->first();
    $this->actingAs(v3033Actor())->get(route('proposals.show', $p))->assertOk()
        ->assertSee('data-detail-layout-v3033="historical"', false)
        ->assertSeeInOrder(['id="ec-detail-overview"', 'id="ec-detail-info"', 'id="ec-detail-calc"', 'id="ec-detail-terms"', 'id="ec-detail-docs"', 'id="ec-detail-crm"', 'id="ec-activity-v305"', 'aria-label="Auditoria e evidências"'], false)
        ->assertSee('R$ 320,48')->assertSee('R$ 3.000,00')
        ->assertDontSee('href="#ecpd-register-v3033"', false);
    expect($p->refresh()->getAttributes())->toBe($before)
        ->and((array) DB::table('ec_proposal_history_metadata')->where('proposal_id', $p->id)->first())->toBe($metadata);
    Http::assertNothingSent();
});

it('preserva as ações por perfil e os formulários de emissão de rascunhos', function (): void {
    $p = v3033Proposal();
    $this->actingAs(v3033Actor(false))->get(route('proposals.show', $p))->assertOk()
        ->assertDontSee('href="#ecpd-register-v3033"', false)
        ->assertDontSee('name="confirm_publish"', false)
        ->assertDontSee('Registrar situação');
    $p->forceFill(['status' => 'draft', 'proposal_numbers' => null, 'issued_on' => null])->save();
    $this->actingAs(v3033Actor())->get(route('proposals.show', $p))->assertOk()
        ->assertSee('href="#ecpd-issue-v3033"', false)
        ->assertSee('id="ecpd-issue-v3033"', false)
        ->assertSee('name="confirm_issue"', false)
        ->assertSee('Editar rascunho');
    Http::assertNothingSent();
});
