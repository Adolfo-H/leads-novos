<?php

use App\Models\EcProposal;
use App\Models\User;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function rd04Manager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

beforeEach(function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    config()->set('agenda_v3035.auto_sync', false);
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
});

it('keeps all proposal status indicators while prioritizing three summary cards', function (): void {
    $this->actingAs(rd04Manager())->get(route('proposals.index'))
        ->assertOk()
        ->assertSee('ec-prospector-commercial.css', false)
        ->assertSee('rd04-kpi-primary', false)
        ->assertSeeInOrder(['Propostas cadastradas', 'Rascunhos', 'Aceitas', 'Resumo completo', 'Emitidas / enviadas', 'Sem negócio no HubSpot'])
        ->assertSee('Todas as propostas');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('keeps the draft summary and existing form action without issuing a document', function (): void {
    $before = DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number');
    $this->actingAs(rd04Manager())->get(route('proposals.create'))
        ->assertOk()
        ->assertSee('rd04-create', false)
        ->assertSee('id="ec26-form"', false)
        ->assertSee('form="ec26-form"', false)
        ->assertSee('A calcular')
        ->assertSee('Salvar rascunho');
    expect(EcProposal::query()->count())->toBe(0)
        ->and(DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number'))->toBe($before);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('keeps the official model library and original pdf links', function (): void {
    $this->actingAs(rd04Manager())->get(route('proposals.templates'))
        ->assertOk()
        ->assertSee('rd04-model-visual', false)
        ->assertSee('Ver PDF do modelo')
        ->assertSee('Modelo oficial')
        ->assertSee('Editar notas internas deste modelo');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('exposes original pricing simulation and configuration sections without changes', function (): void {
    $this->actingAs(rd04Manager())->get(route('proposals.pricing'))
        ->assertOk()
        ->assertSee('href="#rd04-prices"', false)
        ->assertSee('href="#rd04-tax"', false)
        ->assertSee('href="#rd04-numbering"', false)
        ->assertSee('data-ec3030-form', false)
        ->assertSee('Tabelas de preços')
        ->assertSee('Numeração global')
        ->assertSee('Tributos');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('preserves historical single pdf import and its explicit confirmation', function (): void {
    $this->actingAs(rd04Manager())->get(route('proposals.import.page'))
        ->assertOk()
        ->assertSee('Selecione um PDF original por vez.')
        ->assertSee('name="document" accept="application/pdf"', false)
        ->assertSee('name="reviewed" value="1" required', false)
        ->assertSee('Guardar proposta no histórico');
    expect(EcProposal::query()->count())->toBe(0);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('provides both agenda layouts without requesting remote calendars', function (): void {
    $this->actingAs(rd04Manager())->get(route('agenda.index'))
        ->assertOk()
        ->assertSee('id="rd04-ag-list" checked', false)
        ->assertSee('id="rd04-ag-week"', false)
        ->assertSee('Lista por dia')
        ->assertSee('Minhas conexões')
        ->assertSee('Disponibilidade da equipe');
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});
