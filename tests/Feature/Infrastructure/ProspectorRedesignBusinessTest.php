<?php

use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function rd02Manager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('separates global company totals from the filtered directory and keeps the creation action', function (): void {
    $this->actingAs(rd02Manager())
        ->get(route('companies.index'))
        ->assertOk()
        ->assertSeeInOrder(['Base completa', 'Pesquisar e filtrar', 'Empresas cadastradas', 'Todos os registros'])
        ->assertSee('Nova empresa')
        ->assertSee('ec-prospector-business.css', false);
});

it('preserves all original company form groups and required identification fields', function (): void {
    $this->actingAs(rd02Manager())
        ->get(route('companies.create'))
        ->assertOk()
        ->assertSeeInOrder(['Campos obrigatórios', 'Identificação', 'Cadastro e localização', 'Canais empresariais'])
        ->assertSee('wire:model="cnpj"', false)
        ->assertSee('wire:submit="save"', false);
});

it('puts the existing commercial context before scores and preserves all dossier sections', function (): void {
    $company = Company::query()->create(['cnpj_root' => '99595202', 'corporate_name' => 'Empresa QA Redesign']);
    $this->actingAs(rd02Manager())
        ->get(route('companies.show', $company))
        ->assertOk()
        ->assertSeeInOrder(['rd02-commercial-context', 'e53-next-action', 'e53-context', 'e53-metrics--four'], false)
        ->assertSee('Empresa QA Redesign')
        ->assertSee('Atividades secundárias')
        ->assertSee('Filtrar CNAEs já exibidos');
});

it('shows selected prospecting criteria without starting external searches', function (): void {
    $this->actingAs(rd02Manager())
        ->get(route('prospecting.index'))
        ->assertOk()
        ->assertSee('Estados selecionados')
        ->assertSee('CNAEs selecionados')
        ->assertSee('Exclusão automática: MEI e Simples Nacional')
        ->assertSee('prv63-picker-trigger', false);
});

it('separates import entry from history and retains the explicit submission', function (): void {
    $this->actingAs(rd02Manager())
        ->get(route('imports.index'))
        ->assertOk()
        ->assertSeeInOrder(['rd02-import-entry', 'Formato aceito', 'rd02-import-guide', 'im65-history-title'], false)
        ->assertSee('wire:submit="process"', false)
        ->assertSee('Duas etapas distintas');
});

it('keeps the prospecting run identity, market criteria and result filters', function (): void {
    $batch = ImportBatch::query()->create([
        'source_type' => 'prospecting',
        'status' => 'completed',
        'metadata' => ['prospecting' => ['filters' => ['states' => ['MT', 'GO'], 'cnaes' => ['4622200']]]],
    ]);

    $this->actingAs(rd02Manager())
        ->get(route('prospecting.show', $batch))
        ->assertOk()
        ->assertSee('Rodada de prospecção')
        ->assertSee('Rodada '.strtoupper(substr($batch->uuid, 0, 8)))
        ->assertSee('Critérios desta rodada')
        ->assertSee('Filtrar resultados de prospecção');
});

it('keeps the lot progress and existing failure filter together with the import result', function (): void {
    $batch = ImportBatch::query()->create([
        'source_type' => 'manual',
        'status' => 'completed',
        'total_rows' => 1,
        'valid_rows' => 1,
        'processed_rows' => 1,
    ]);
    $batch->items()->create([
        'row_number' => 1,
        'raw_cnpj' => '11222333000181',
        'status' => 'failed',
        'error_message' => 'Falha sintética',
    ]);

    Livewire::actingAs(rd02Manager())
        ->test('pages::imports.index')
        ->call('openBatch', $batch->id)
        ->assertSet('batchId', $batch->id)
        ->assertSee('rd02-failed-count', false)
        ->set('statusFilter', 'failed')
        ->assertSet('statusFilter', 'failed')
        ->assertSee('Registros do lote');
});
