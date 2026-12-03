<?php

// EC_RETIRED_COMMERCIAL_MANAGEMENT_V1
use App\Models\User;
use App\Services\CommercialManagementMetricsService;
use Illuminate\Support\Facades\Route;

it('retira integralmente a tela antiga de gestão sem retirar o módulo Leads', function (): void {
    expect(Route::has('leads.management'))->toBeFalse()
        ->and(Route::has('leads.index'))->toBeTrue()
        ->and(Route::has('contacts.whatsapp'))->toBeTrue()
        ->and(Route::has('proposals.index'))->toBeTrue()
        ->and(file_exists(resource_path('views/pages/leads/⚡management.blade.php')))->toBeFalse()
        ->and(file_exists(resource_path('css/commercial-management.css')))->toBeFalse()
        ->and(file_exists(resource_path('css/commercial-management-consolidated.css')))->toBeFalse()
        ->and(file_exists(app_path('Services/LeadAutoDistributionService.php')))->toBeFalse();

    $css = file_get_contents(resource_path('css/app.css'));
    expect($css)->not->toContain("@import './commercial-management.css';")
        ->not->toContain("@import './commercial-management-consolidated.css';");

    foreach ([User::ROLE_MANAGER, User::ROLE_SELLER] as $role) {
        $actor = User::factory()->create(['email_verified_at' => now(), 'commercial_role' => $role]);
        $this->actingAs($actor)->get('/leads/gestao')->assertNotFound();
        $this->get(route('leads.index'))->assertOk()->assertDontSee('Gestão Comercial');
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Gestão Comercial');
    }
});

it('mantém os títulos sem o prefixo de relacionamento e preserva as métricas compartilhadas', function (): void {
    $wa = file_get_contents(resource_path('views/pages/contacts/⚡whatsapp.blade.php'));
    $shell = file_get_contents(resource_path('views/components/proposals/shell.blade.php'));
    $dashboard = file_get_contents(resource_path('views/livewire/dashboard-overview/commercial.blade.php'));

    expect($wa)->toContain('<p class="wpr-kicker">VERIFICAÇÃO WHATSAPP</p>')
        ->not->toContain('RELACIONAMENTO <span> / </span> VERIFICAÇÃO WHATSAPP')
        ->and($shell)->toContain('<span class="eyebrow">PROPOSTAS COMERCIAIS</span>')
        ->not->toContain('RELACIONAMENTO / PROPOSTAS COMERCIAIS')
        ->and($dashboard)->toContain("route('leads.index', ['staleOnly' => 1])")
        ->not->toContain("route('leads.management')")
        ->and(app(CommercialManagementMetricsService::class)->summary())->toHaveKey('stale_total');
});
