<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

function ecAgendaSharedLayoutDocument(string $html): DOMXPath
{
    $doc = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    return new DOMXPath($doc);
}

it('uses the shared commercial shell in both agenda pages without redundant headings', function (string $routeName): void {
    Http::preventStrayRequests();
    config(['agenda_microsoft.enabled' => false]);
    $actor = User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
    $response = $this->actingAs($actor)->get(route($routeName))->assertOk();
    $response->assertDontSee('EXPORTCONTROL · EQUIPE')->assertDontSee('EXPORTCONTROL · MICROSOFT 365');
    $html = $response->getContent();
    expect($html)->toBeString();
    $xpath = ecAgendaSharedLayoutDocument((string) $html);
    expect($xpath->evaluate('count(//body[contains(concat(" ", normalize-space(@class), " "), " ec-dashboard-mode ")])'))->toBe(1.0)
        ->and($xpath->evaluate('count(//*[contains(concat(" ", normalize-space(@class), " "), " ec-topbar-eyebrow ")])'))->toBe(0.0);
    $labels = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ec-topbar-title ")]');
    expect($labels)->not->toBeFalse();
    expect($labels->length)->toBeGreaterThan(0);
    foreach ($labels as $label) {
        expect(trim($label->textContent))->toBe('Agenda');
    }
    Http::assertNothingSent();
})->with(['agenda.index', 'agenda.microsoft.index']);

it('offers setup guidance only until the delegated Microsoft configuration is ready', function (): void {
    Http::preventStrayRequests();
    $actor = User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
    config(['agenda_microsoft.enabled' => false]);
    $this->actingAs($actor)->get(route('agenda.microsoft.index'))->assertOk()
        ->assertSee('Integração ainda não habilitada')->assertSee('Abrir Microsoft Entra')->assertDontSee('Conectar Microsoft 365');
    config([
        'agenda_microsoft.enabled' => true,
        'agenda_microsoft.tenant_id' => '11111111-1111-1111-1111-111111111111',
        'agenda_microsoft.client_id' => '22222222-2222-2222-2222-222222222222',
        'agenda_microsoft.client_secret' => 'fake-local-config-secret',
        'agenda_microsoft.redirect_uri' => 'https://prospector.example.test/agenda/microsoft/retorno',
    ]);
    $this->get(route('agenda.microsoft.index'))->assertOk()->assertSee('Conectar Microsoft 365')
        ->assertDontSee('Integração ainda não habilitada')->assertDontSee('fake-local-config-secret');
    Http::assertNothingSent();
});
