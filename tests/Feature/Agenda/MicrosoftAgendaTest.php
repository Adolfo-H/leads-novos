<?php

use App\Models\AgendaMicrosoftConnection;
use App\Models\User;
use App\Services\Agenda\MicrosoftAgendaAccounts;
use App\Services\Agenda\MicrosoftAgendaException;
use App\Services\Agenda\MicrosoftGraphCalendar;
use App\Services\Agenda\MicrosoftMeetingData;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['agenda_microsoft.enabled' => true, 'agenda_microsoft.tenant_id' => '11111111-1111-1111-1111-111111111111', 'agenda_microsoft.client_id' => '22222222-2222-2222-2222-222222222222', 'agenda_microsoft.client_secret' => 'fake-client-secret', 'agenda_microsoft.redirect_uri' => 'https://prospector.example.test/agenda/microsoft/retorno']);
});

function msAgendaActor(): User
{
    return User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
}

function msAgendaToken(): array
{
    return ['access_token' => 'fake-access', 'refresh_token' => 'fake-refresh', 'expires_in' => 3600, 'scope' => 'User.Read Calendars.ReadWrite', 'token_type' => 'Bearer'];
}

function msAgendaConnected(User $user, bool $expired = false): AgendaMicrosoftConnection
{
    return AgendaMicrosoftConnection::query()->create(['user_id' => $user->id, 'remote_id' => sprintf('33333333-3333-3333-3333-%012d', $user->id), 'email' => $user->email, 'mailbox_email' => $user->email, 'configuration_key' => app(MicrosoftGraphCalendar::class)->configuration()['key'], 'token_cipher' => Crypt::encryptString(json_encode(msAgendaToken(), JSON_THROW_ON_ERROR)), 'expires_at' => time() + ($expired ? -600 : 3600)]);
}

function msAgendaEvent(User $user, array $overrides = []): array
{
    return array_replace(['id' => 'event123=', 'subject' => 'Demonstração', 'start' => ['dateTime' => '2027-01-05T17:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2027-01-05T18:00:00.0000000', 'timeZone' => 'UTC'], 'changeKey' => 'key123=', 'organizer' => ['emailAddress' => ['address' => $user->email]], 'isOrganizer' => true, 'isAllDay' => false, 'isCancelled' => false, 'isOnlineMeeting' => true, 'type' => 'singleInstance', 'location' => ['displayName' => 'Online'], 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/fake'], 'bodyPreview' => 'Pauta', 'attendees' => [['emailAddress' => ['name' => 'Cliente', 'address' => 'cliente@example.test'], 'type' => 'required', 'status' => ['response' => 'accepted']]]], $overrides);
}

function msAgendaForm(array $override = []): array
{
    return array_replace(['operation' => (string) Str::uuid(), 'confirm' => '1', 'subject' => 'Demonstração', 'start' => '2027-01-05T14:00', 'end' => '2027-01-05T15:00', 'location' => 'Online', 'required_attendees' => 'cliente@example.test', 'optional_attendees' => '', 'teams' => '1', 'notes' => 'Pauta'], $override);
}

it('blocks unauthenticated access and keeps the ICS agenda available with Microsoft disabled', function (): void {
    $this->get(route('agenda.microsoft.index'))->assertRedirect(route('login'));
    config(['agenda_microsoft.enabled' => false]);
    $actor = msAgendaActor();
    $this->actingAs($actor)->get(route('agenda.index'))->assertOk()->assertSee('Minhas reuniões');
    $this->get(route('agenda.microsoft.index'))->assertOk()->assertSee('Integração ainda não habilitada');
    $this->post(route('agenda.microsoft.store'), msAgendaForm())->assertSessionHas('ms_error');
    Http::assertNothingSent();
});

it('uses a single-tenant authorization URL with PKCE and rejects a forged callback without calling Microsoft', function (): void {
    $user = msAgendaActor();
    $response = $this->actingAs($user)->post(route('agenda.microsoft.connect'), ['confirm' => '1']);
    $response->assertRedirect();
    $url = $response->headers->get('Location');
    expect($url)->toStartWith('https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/')->toContain('code_challenge_method=S256')->not->toContain('fake-client-secret');
    $this->get(route('agenda.microsoft.callback', ['state' => 'forged', 'code' => 'fake']))->assertSessionHas('ms_error');
    expect(AgendaMicrosoftConnection::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('connects the correct Microsoft identity and encrypts tokens at rest', function (): void {
    $actor = msAgendaActor();
    Http::fake([
        'https://login.microsoftonline.com/*/oauth2/v2.0/token' => Http::response(msAgendaToken()),
        'https://graph.microsoft.com/v1.0/me?*' => Http::response(['id' => '33333333-3333-3333-3333-333333333333', 'mail' => $actor->email]),
    ]);
    $this->actingAs($actor)->post(route('agenda.microsoft.connect'), ['confirm' => '1'])->assertRedirect();
    $state = session('agenda_microsoft_oauth.state');
    $this->get(route('agenda.microsoft.callback', ['state' => $state, 'code' => 'fake-code']))->assertSessionHas('ms_ok');
    $connection = AgendaMicrosoftConnection::query()->firstOrFail();
    expect($connection->user_id)->toBe($actor->id)->and($connection->token_cipher)->not->toContain('fake-refresh');
    expect(Crypt::decryptString($connection->token_cipher))->toContain('fake-refresh');
    $this->get(route('agenda.microsoft.callback', ['state' => $state, 'code' => 'fake-code']))->assertSessionHas('ms_error');
    Http::assertSentCount(2);
});

it('rejects another Microsoft mailbox even if the OAuth token was issued', function (): void {
    $user = msAgendaActor();
    Http::fake(['https://login.microsoftonline.com/*/oauth2/v2.0/token' => Http::response(msAgendaToken()), 'https://graph.microsoft.com/v1.0/me?*' => Http::response(['id' => '33333333-3333-3333-3333-333333333333', 'mail' => 'other@example.test'])]);
    $this->actingAs($user)->post(route('agenda.microsoft.connect'), ['confirm' => '1']);
    $this->get(route('agenda.microsoft.callback', ['state' => session('agenda_microsoft_oauth.state'), 'code' => 'fake-code']))->assertSessionHas('ms_error');
    expect(AgendaMicrosoftConnection::query()->count())->toBe(0);
});

it('creates a Teams calendar meeting once with real Graph invitation fields and UTC dates', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar?*' => Http::response(['canEdit' => true, 'allowedOnlineMeetingProviders' => ['teamsForBusiness']]), 'https://graph.microsoft.com/v1.0/me/calendar/events' => Http::response(['id' => 'event123='], 201)]);
    $form = msAgendaForm(['required_attendees' => 'CLIENTE@example.test;cliente@example.test', 'optional_attendees' => 'diretor@example.test']);
    $this->actingAs($actor)->post(route('agenda.microsoft.store'), $form)->assertSessionHas('ms_ok');
    Http::assertSent(function (Request $request) use ($form): bool {
        return $request->method() === 'POST' && str_ends_with($request->url(), '/calendar/events') && $request['transactionId'] === $form['operation'] && $request['isOnlineMeeting'] === true && $request['onlineMeetingProvider'] === 'teamsForBusiness' && $request['start']['dateTime'] === '2027-01-05T17:00:00' && count($request['attendees']) === 2;
    });
    $this->post(route('agenda.microsoft.store'), $form)->assertSessionHas('ms_error');
    expect(DB::table('ec_agenda_microsoft_operations')->where('state', 'succeeded')->count())->toBe(1);
    Http::assertSentCount(3); // calendar preflight twice, one creation.
});

it('does not create meetings when Teams capability is not confirmed', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar?*' => Http::response(['canEdit' => true, 'allowedOnlineMeetingProviders' => []])]);
    $this->actingAs($actor)->post(route('agenda.microsoft.store'), msAgendaForm())->assertSessionHas('ms_error');
    Http::assertSentCount(1);
    expect(DB::table('ec_agenda_microsoft_operations')->count())->toBe(0);
});

it('shows a paginated calendar with escaped titles and own meeting controls', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(function (Request $request) use ($actor) {
        if (str_contains($request->url(), '/me/calendar?')) {
            return Http::response(['canEdit' => true, 'allowedOnlineMeetingProviders' => ['teamsForBusiness']]);
        }
        if (str_contains($request->url(), 'skiptoken=')) {
            return Http::response(['value' => [msAgendaEvent($actor, ['id' => 'event2=', 'subject' => 'Segunda página'])]]);
        }
        if (str_contains($request->url(), '/calendarView?')) {
            return Http::response(['value' => [msAgendaEvent($actor, ['subject' => '<script>alert(1)</script>'])], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/calendarView?%24skiptoken=next']);
        }

        return Http::response(msAgendaEvent($actor));
    });
    $this->actingAs($actor)->get(route('agenda.microsoft.index', ['event' => 'event123=']))->assertOk()->assertSee('Segunda página')->assertSee('Editar / remarcar / convidados')->assertSee('Aceitou')->assertDontSee('<script>alert(1)</script>', false);
    Http::assertSentCount(4);
});

it('rejects off-origin continuation links and does not present incomplete results', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar?*' => Http::response(['canEdit' => true, 'allowedOnlineMeetingProviders' => []]), 'https://graph.microsoft.com/v1.0/me/calendarView?*' => Http::response(['value' => [msAgendaEvent($actor)], '@odata.nextLink' => 'https://evil.example.test/steal'])]);
    $this->actingAs($actor)->get(route('agenda.microsoft.index'))->assertOk()->assertSee('Paginação do calendário inválida')->assertDontSee('Nenhum compromisso retornado');
    Http::assertSentCount(2);
});

it('reschedules an own meeting and modifies invitees without replacing the Teams body', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(function (Request $request) use ($actor) {
        return Http::response(msAgendaEvent($actor), 200);
    });
    $this->actingAs($actor)->post(route('agenda.microsoft.update'), msAgendaForm(['event_id' => 'event123=', 'change_key' => 'key123=', 'start' => '2027-01-06T14:00', 'end' => '2027-01-06T15:00', 'required_attendees' => 'outro@example.test']))->assertSessionHas('ms_ok');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && ! isset($request['body']) && ! isset($request['isOnlineMeeting']) && $request['start']['dateTime'] === '2027-01-06T17:00:00' && $request['attendees'][0]['emailAddress']['address'] === 'outro@example.test');
    expect(DB::table('ec_agenda_microsoft_operations')->where('kind', 'update')->where('state', 'succeeded')->count())->toBe(1);
});

it('rejects editing an invitation received from another organizer or an outdated version', function (string $case): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar/events/*' => Http::response(msAgendaEvent($actor, $case === 'foreign' ? ['isOrganizer' => false] : ['changeKey' => 'other=']))]);
    $this->actingAs($actor)->post(route('agenda.microsoft.update'), msAgendaForm(['event_id' => 'event123=', 'change_key' => 'key123=']))->assertSessionHas('ms_error');
    Http::assertSentCount(1);
    expect(DB::table('ec_agenda_microsoft_operations')->count())->toBe(0);
})->with(['foreign', 'stale']);

it('cancels an own meeting with the custom message through Graph', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(fn (Request $request) => $request->method() === 'POST' ? Http::response(null, 202) : Http::response(msAgendaEvent($actor)));
    $this->actingAs($actor)->post(route('agenda.microsoft.cancel'), ['event_id' => 'event123=', 'change_key' => 'key123=', 'operation' => (string) Str::uuid(), 'confirm' => '1', 'comment' => 'Vamos remarcar futuramente.'])->assertSessionHas('ms_ok');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/cancel') && $r['comment'] === 'Vamos remarcar futuramente.');
    expect(DB::table('ec_agenda_microsoft_operations')->where('state', 'succeeded')->count())->toBe(1);
});

it('blocks further writes after an uncertain result and requires the same owner to reconcile', function (): void {
    $actor = msAgendaActor();
    msAgendaConnected($actor);
    Http::fake(['https://graph.microsoft.com/v1.0/me/calendar/events' => Http::response([], 503)]);
    $form = msAgendaForm(['teams' => '0']);
    $this->actingAs($actor)->post(route('agenda.microsoft.store'), $form)->assertSessionHas('ms_error');
    expect(DB::table('ec_agenda_microsoft_operations')->where('id', $form['operation'])->value('state'))->toBe('uncertain');
    $this->post(route('agenda.microsoft.store'), msAgendaForm(['teams' => '0']))->assertSessionHas('ms_error');
    $other = msAgendaActor();
    msAgendaConnected($other);
    $this->actingAs($other)->post(route('agenda.microsoft.reconcile'), ['operation' => $form['operation'], 'confirm' => '1'])->assertSessionHas('ms_error');
    $this->actingAs($actor)->post(route('agenda.microsoft.reconcile'), ['operation' => $form['operation'], 'confirm' => '1'])->assertSessionHas('ms_ok');
    expect(DB::table('ec_agenda_microsoft_operations')->where('id', $form['operation'])->value('state'))->toBe('reconciled');
    Http::assertSentCount(1);
});

it('renews an expiring token under the same identity and disconnects without touching external events', function (): void {
    $actor = msAgendaActor();
    $row = msAgendaConnected($actor, true);
    Http::fake(['https://login.microsoftonline.com/*/oauth2/v2.0/token' => Http::response(array_replace(msAgendaToken(), ['access_token' => 'new-access', 'refresh_token' => 'new-refresh'])), 'https://graph.microsoft.com/v1.0/me?*' => Http::response(['id' => $row->remote_id, 'mail' => $actor->email])]);
    expect(app(MicrosoftAgendaAccounts::class)->access($actor)['token'])->toBe('new-access');
    $this->actingAs($actor)->post(route('agenda.microsoft.disconnect'), ['confirm' => '1'])->assertSessionHas('ms_ok');
    expect($row->fresh()->token_cipher)->toBeNull();
    Http::assertSentCount(2);
});

it('rejects invalid dates, overlapping invite roles and unsafe links', function (): void {
    expect(fn () => MicrosoftMeetingData::times('2027-02-30T14:00', '2027-03-02T15:00'))->toThrow(MicrosoftAgendaException::class);
    expect(fn () => MicrosoftMeetingData::attendees('a@example.test', 'A@example.test', 'owner@example.test'))->toThrow(MicrosoftAgendaException::class);
    expect(MicrosoftMeetingData::joinUrl('https://teams.microsoft.com.evil.example.test'))->toBeNull();
    expect(fn () => MicrosoftMeetingData::nextPage('https://graph.microsoft.com@evil.example.test/v1.0/me/calendarView?x=y'))->toThrow(MicrosoftAgendaException::class);
});
