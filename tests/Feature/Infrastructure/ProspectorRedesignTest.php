<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

function rd01Manager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('keeps a single request-access link and the accessible password toggle on login', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Solicitar acesso à plataforma')
        ->assertDontSee('Não tem acesso?')
        ->assertSee('rd01-password-toggle', false)
        ->assertSee('aria-controls="password"', false)
        ->assertSee('aria-pressed="false"', false);
});

it('shows actionable manager priorities before the general dashboard totals', function (): void {
    $this->actingAs(rd01Manager())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['rd01-priorities', 'rd01-priority-0', 'rd01-priority-1', 'ef29-kpis'], false);
});

it('opens the lead queue with urgent and unassigned shortcuts in the new hierarchy', function (): void {
    $this->actingAs(rd01Manager())
        ->get(route('leads.index'))
        ->assertOk()
        ->assertSeeInOrder(['rd01-lead-kpis', 'rd01-urgent', 'rd01-today', 'rd01-unassigned'], false)
        ->assertSee('Empresas para trabalhar');
});

it('keeps all original contact filters in one native form', function (): void {
    $this->actingAs(rd01Manager())
        ->get(route('contacts.index', ['fonte' => 'hubspot', 'porPagina' => 25]))
        ->assertOk()
        ->assertSee('rd01-contact-advanced', false)
        ->assertSee('rd01-filter-active', false)
        ->assertSee('name="fonte"', false)
        ->assertSee('name="filtro"', false)
        ->assertSee('name="wa"', false)
        ->assertSee('name="ordem"', false)
        ->assertSee('name="porPagina"', false);
});

it('keeps the manager whatsapp screen and separate account preferences available', function (): void {
    $this->actingAs(rd01Manager());
    $this->get(route('contacts.whatsapp'))->assertOk()->assertSee('data-ec-redesign="whatsapp"', false);
    $this->get(route('profile.edit'))->assertOk()->assertSee('rd01-danger-zone', false)->assertSee('Excluir minha conta');
    $this->get(route('appearance.edit'))->assertOk()->assertSee('rd01-preview-light', false)->assertSee('rd01-preview-dark', false)->assertSee('rd01-preview-system', false);
    $this->get(route('password.confirm'))->assertOk()->assertSee('página solicitada');
});

it('separates account tabs from the request history without changing authorization', function (): void {
    $approver = rd01Manager();
    config(['access_requests.approver_email' => $approver->email]);
    $this->actingAs($approver)
        ->get(route('access.requests.index'))
        ->assertOk()
        ->assertSee('Histórico de solicitações')
        ->assertSee('Contas de usuários');
});
