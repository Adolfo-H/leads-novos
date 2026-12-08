<?php

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\ProposalOneDriveV3030;
use App\Services\Proposals\ProposalPricing;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    Http::preventStrayRequests();
    Storage::fake('local');
    config(['proposal_onedrive_v3030.enabled' => false]);
});

function v3030Actor(string $role = User::ROLE_MANAGER): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => $role])->save();

    return $user;
}

function v3030Record(string $origin = 'new', string $status = 'issued'): EcProposal
{
    return EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => $origin, 'status' => $status,
        'client_name' => 'SONORA ESTANCIA S/A', 'service_codes' => ['LICENCIAMENTO'],
        'issued_on' => '2026-12-04', 'proposal_numbers' => ['LICENCIAMENTO' => 999999],
    ]);
}

function v3030Pdf(EcProposal $proposal, string $bytes): void
{
    $path = 'proposals/'.$proposal->public_id.'/official.pdf';
    Storage::disk('local')->put($path, $bytes);
    $proposal->documents()->create(['kind' => 'proposal_pdf', 'service' => 'LICENCIAMENTO', 'storage_path' => $path, 'original_name' => 'EC_2026_999999_LICENCIAMENTO.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]);
}

it('simula volume mensal e anual com os mesmos valores oficiais e sem criar registros', function (): void {
    $actor = v3030Actor(User::ROLE_SELLER);
    $base = ['service_codes' => ['LICENCIAMENTO', 'ACOMPANHAMENTO'], 'price_date' => '2026-11-23', 'recurring_basis' => 'monthly', 'recurring_quantity' => 500];
    $expected = app(ProposalPricing::class)->quote(['service_codes' => $base['service_codes'], 'price_date' => $base['price_date'], 'recurring_total' => 6000]);
    $before = DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number');
    $monthly = $this->actingAs($actor)->postJson(route('proposals.quick-quote-v3030'), $base)->assertOk()->assertJsonPath('monthly', $expected['monthly_final'])->assertJsonPath('total_one_time', $expected['one_time_final']);
    $annual = $this->postJson(route('proposals.quick-quote-v3030'), array_replace($base, ['recurring_basis' => 'annual', 'recurring_quantity' => 6000]))->assertOk();
    expect($annual->json())->toBe($monthly->json())->and(EcProposal::query()->count())->toBe(0)->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0)->and(DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number'))->toBe($before);
    Http::assertNothingSent();
});

it('aplica isenção somente ao licenciamento e conserva os valores retroativos', function (): void {
    $actor = v3030Actor();
    $data = ['service_codes' => ['LICENCIAMENTO', 'RETROATIVAS'], 'price_date' => '2026-11-23', 'recurring_basis' => 'annual', 'recurring_quantity' => 3265, 'retro_total' => 1600];
    $normal = $this->actingAs($actor)->postJson(route('proposals.quick-quote-v3030'), $data)->assertOk()->json();
    $this->postJson(route('proposals.quick-quote-v3030'), $data + ['license_setup_waived' => true])->assertOk()->assertJsonPath('monthly', $normal['monthly'])->assertJsonPath('implementation', '0.00')->assertJsonPath('one_time', $normal['one_time'])->assertJsonPath('items.0.implementation_state', 'waived');
    Http::assertNothingSent();
});

it('simula DF-e por CNPJ sem cobrar volume desconhecido e NFS-e pela média', function (): void {
    $data = ['service_codes' => ['DFE', 'NFSE'], 'price_date' => '2026-11-23', 'dfe_cnpj_count' => 3, 'nfse_cnpj_count' => 3, 'nfse_basis' => 'annual', 'nfse_quantity' => 123];
    $this->actingAs(v3030Actor())->postJson(route('proposals.quick-quote-v3030'), $data)->assertOk()->assertJsonPath('monthly', '378.01')->assertJsonPath('items.0.implementation_state', 'not_priced');
    $this->postJson(route('proposals.quick-quote-v3030'), $data + ['dfe_basis' => 'annual', 'dfe_quantity' => 100000])->assertOk()->assertJsonPath('monthly', '378.01');
    Http::assertNothingSent();
});

it('rejeita falta de volume, acesso não autenticado e usuário sem perfil comercial', function (): void {
    $url = route('proposals.quick-quote-v3030');
    $data = ['service_codes' => ['LICENCIAMENTO'], 'price_date' => '2026-11-23'];
    $this->postJson($url, $data)->assertUnauthorized();
    $visitor = v3030Actor();
    // Factory default is manager; explicitly use an in-memory unauthorized user for the request.
    $visitor->forceFill(['commercial_role' => 'visitor']);
    $this->actingAs($visitor)->postJson($url, $data)->assertForbidden();
    $this->actingAs(v3030Actor())->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('recurring_quantity');
});

it('mostra a calculadora sem abrir documentos nem gravar dados', function (): void {
    $this->actingAs(v3030Actor())->get(route('proposals.pricing'))->assertOk()->assertSee('Calculadora comercial')->assertSee('Média de notas por mês')->assertSee('ec-proposal-quick-quote-v3030.js');
    expect(EcProposal::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('copia PDFs emitidos para a pasta da empresa, sem sobrescrever ou mudar a proposta', function (): void {
    $root = sys_get_temp_dir().'/ec3030-test-'.Str::random(12);
    File::ensureDirectoryExists($root);
    try {
        config(['proposal_onedrive_v3030.enabled' => true, 'proposal_onedrive_v3030.root' => $root]);
        $p = v3030Record();
        $bytes = '%PDF-1.4 fixture v3030';
        v3030Pdf($p, $bytes);
        $before = $p->refresh()->getAttributes();
        $actor = v3030Actor();
        app(ProposalOneDriveV3030::class)->afterIssue($actor, $p);
        $path = $root.'/SONORA ESTANCIA S A/EC_2026_999999_LICENCIAMENTO.pdf';
        expect(file_get_contents($path))->toBe($bytes);
        $this->actingAs($actor)->post(route('proposals.onedrive-v3030', $p))->assertRedirect(route('proposals.show', $p));
        expect(count(File::files(dirname($path))))->toBe(1)->and($p->refresh()->getAttributes())->toBe($before);
        expect(DB::table('ec_proposal_events')->where('proposal_id', $p->id)->where('event', ProposalOneDriveV3030::COPIED)->count())->toBe(2);
        $this->actingAs(v3030Actor(User::ROLE_SELLER))->post(route('proposals.onedrive-v3030', $p))->assertForbidden();
        Http::assertNothingSent();
    } finally {
        File::deleteDirectory($root);
    }
});

it('preserva o PDF e a situação emitida quando a pasta OneDrive está indisponível', function (): void {
    $p = v3030Record();
    v3030Pdf($p, '%PDF-1.4 fixture');
    config(['proposal_onedrive_v3030.enabled' => true, 'proposal_onedrive_v3030.root' => sys_get_temp_dir().'/ec3030-missing-'.Str::random(12)]);
    $before = $p->refresh()->getAttributes();
    app(ProposalOneDriveV3030::class)->afterIssue(v3030Actor(), $p);
    expect($p->refresh()->getAttributes())->toBe($before)->and(DB::table('ec_proposal_events')->where('proposal_id', $p->id)->where('event', ProposalOneDriveV3030::FAILED)->count())->toBe(1);
    expect(Storage::disk('local')->exists('proposals/'.$p->public_id.'/official.pdf'))->toBeTrue();
});

it('não exporta histórico ou rascunho', function (): void {
    $actor = v3030Actor();
    foreach ([v3030Record('imported'), v3030Record('new', 'draft')] as $p) {
        $this->actingAs($actor)->post(route('proposals.onedrive-v3030', $p))->assertStatus(422);
    }
    Http::assertNothingSent();
});

it('preflights all official PDF names before creating any OneDrive copy', function (): void {
    $root = sys_get_temp_dir().'/ec3030-audit07-'.Str::random(12);
    File::ensureDirectoryExists($root);
    try {
        config(['proposal_onedrive_v3030.enabled' => true, 'proposal_onedrive_v3030.root' => $root]);
        $p = v3030Record();
        v3030Pdf($p, '%PDF-1.4 individual fixture');
        $bytes = '%PDF-1.4 consolidated fixture';
        $path = 'proposals/'.$p->public_id.'/consolidated.pdf';
        Storage::disk('local')->put($path, $bytes);
        $p->documents()->create(['kind' => 'consolidated_pdf', 'storage_path' => $path, 'original_name' => '../invalid.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]);
        $actor = v3030Actor();
        expect(fn () => app(ProposalOneDriveV3030::class)->copy($actor, $p))->toThrow(RuntimeException::class, 'Nome do PDF inválido.');
        expect(File::directories($root))->toBe([]);
        expect(Storage::disk('local')->exists($path))->toBeTrue();
    } finally {
        File::deleteDirectory($root);
    }
});

it('blocks OneDrive copying a valid PDF referenced outside its own proposal folder', function (): void {
    $root = sys_get_temp_dir().'/ec3030-audit07-'.Str::random(12);
    File::ensureDirectoryExists($root);
    try {
        config(['proposal_onedrive_v3030.enabled' => true, 'proposal_onedrive_v3030.root' => $root]);
        $p = v3030Record();
        $bytes = '%PDF-1.4 another proposal fixture';
        $path = 'proposals/'.Str::uuid().'/official.pdf';
        Storage::disk('local')->put($path, $bytes);
        $p->documents()->create(['kind' => 'proposal_pdf', 'service' => 'LICENCIAMENTO', 'storage_path' => $path, 'original_name' => 'official.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]);
        $actor = v3030Actor();
        expect(fn () => app(ProposalOneDriveV3030::class)->copy($actor, $p))->toThrow(RuntimeException::class, 'Documento fora dos limites de cópia de PDFs oficiais.');
        expect(File::directories($root))->toBe([]);
        expect(Storage::disk('local')->exists($path))->toBeTrue();
    } finally {
        File::deleteDirectory($root);
    }
});
