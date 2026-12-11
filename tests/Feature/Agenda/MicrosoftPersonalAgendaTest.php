<?php

use App\Models\AgendaMicrosoftConnection;
use App\Models\User;
use App\Services\Agenda\MicrosoftAgendaAccounts;
use App\Services\Agenda\MicrosoftAgendaException;
use App\Services\Agenda\MicrosoftGraphCalendar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

function msPersonalActor(): User
{
    return User::factory()->create(['email' => 'commercial@example.test', 'commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
}

function msPersonalToken(): array
{
    return ['access_token' => 'fake-personal-access', 'refresh_token' => 'fake-personal-refresh', 'expires_in' => 3600, 'scope' => 'User.Read Calendars.ReadWrite', 'token_type' => 'Bearer'];
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['agenda_microsoft.enabled' => true, 'agenda_microsoft.tenant_id' => 'consumers', 'agenda_microsoft.client_id' => '22222222-2222-2222-2222-222222222222', 'agenda_microsoft.client_secret' => 'fake-client-secret', 'agenda_microsoft.redirect_uri' => 'https://prospector.example.test/agenda/microsoft/retorno', 'agenda_microsoft.personal_local_email' => 'commercial@example.test', 'agenda_microsoft.personal_microsoft_email' => 'person@hotmail.com']);
});

it('authorizes only the explicit local to personal account binding', function (): void {
    $graph = app(MicrosoftGraphCalendar::class);
    expect($graph->configured())->toBeTrue()
        ->and($graph->authorizedEmail('Commercial@example.test'))->toBe('person@hotmail.com')
        ->and($graph->allowedEmail('other@example.test'))->toBeNull();
    expect(fn () => $graph->authorizationUrl('state', 'verifier', 'other@example.test'))->toThrow(MicrosoftAgendaException::class);
    expect($graph->authorizationUrl('state', 'verifier', 'commercial@example.test'))->toStartWith('https://login.microsoftonline.com/consumers/')->toContain('login_hint=person%40hotmail.com', 'code_challenge_method=S256')->not->toContain('fake-client-secret');
    Http::assertNothingSent();
});

it('fails closed for missing personal mapping and keeps corporate mode separate', function (): void {
    $graph = app(MicrosoftGraphCalendar::class);
    config(['agenda_microsoft.personal_microsoft_email' => '']);
    expect($graph->configured())->toBeFalse()->and($graph->allowedEmail('commercial@example.test'))->toBeNull();
    config(['agenda_microsoft.tenant_id' => '11111111-1111-1111-1111-111111111111']);
    expect($graph->configured())->toBeTrue()->and($graph->authorizedEmail('other@example.test'))->toBe('other@example.test');
    Http::assertNothingSent();
});

it('connects the authorized personal account to its own local manager and refreshes only that identity', function (): void {
    $actor = msPersonalActor();
    Http::fake([
        'https://login.microsoftonline.com/consumers/oauth2/v2.0/token' => Http::response(msPersonalToken()),
        'https://graph.microsoft.com/v1.0/me?*' => Http::response(['id' => '0123456789ABCDEF', 'mail' => 'person@hotmail.com']),
    ]);
    $this->actingAs($actor)->post(route('agenda.microsoft.connect'), ['confirm' => '1'])->assertRedirect();
    $this->get(route('agenda.microsoft.callback', ['state' => session('agenda_microsoft_oauth.state'), 'code' => 'fake-code']))->assertSessionHas('ms_ok');
    $row = AgendaMicrosoftConnection::query()->firstOrFail();
    expect($row->user_id)->toBe($actor->id)->and($row->email)->toBe('person@hotmail.com')->and($row->remote_id)->toBe('0123456789ABCDEF')->and($row->token_cipher)->not->toContain('fake-personal-refresh');
    expect(Crypt::decryptString($row->token_cipher))->toContain('fake-personal-refresh');
    $row->update(['expires_at' => time() - 100]);
    expect(app(MicrosoftAgendaAccounts::class)->access($actor)['email'])->toBe('person@hotmail.com');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/consumers/oauth2/v2.0/token') && $request['grant_type'] === 'refresh_token');
    Http::assertSentCount(4);
    config(['agenda_microsoft.personal_microsoft_email' => 'other@hotmail.com']);
    expect(app(MicrosoftAgendaAccounts::class)->connected($actor))->toBeFalse();
    expect(fn () => app(MicrosoftAgendaAccounts::class)->access($actor))->toThrow(MicrosoftAgendaException::class);
    Http::assertSentCount(4);
});

it('rejects a different Microsoft account despite valid OAuth credentials', function (): void {
    $actor = msPersonalActor();
    Http::fake([
        'https://login.microsoftonline.com/consumers/oauth2/v2.0/token' => Http::response(msPersonalToken()),
        'https://graph.microsoft.com/v1.0/me?*' => Http::response(['id' => '0123456789ABCDEF', 'mail' => 'other@hotmail.com']),
    ]);
    $this->actingAs($actor)->post(route('agenda.microsoft.connect'), ['confirm' => '1']);
    $this->get(route('agenda.microsoft.callback', ['state' => session('agenda_microsoft_oauth.state'), 'code' => 'fake-code']))->assertSessionHas('ms_error');
    expect(AgendaMicrosoftConnection::query()->count())->toBe(0);
});

it('does not expose or authorize the personal account for another local manager', function (): void {
    $other = User::factory()->create(['email' => 'other@example.test', 'commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
    $this->actingAs($other)->get(route('agenda.microsoft.index'))->assertOk()->assertDontSee('person@hotmail.com')->assertDontSee('Conectar Microsoft 365');
    $this->post(route('agenda.microsoft.connect'), ['confirm' => '1'])->assertSessionHas('ms_error');
    expect(session('agenda_microsoft_oauth'))->toBeNull();
    Http::assertNothingSent();
});

it('does not infer Teams availability from the personal subscription', function (): void {
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar?*' => Http::response(['canEdit' => true, 'allowedOnlineMeetingProviders' => []])]);
    expect(app(MicrosoftGraphCalendar::class)->supportsTeams('fake'))->toBeFalse();
    Http::assertSentCount(1);
});
