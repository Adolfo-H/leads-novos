<?php

use App\Models\User;
use App\Services\Agenda\TeamAgendaV3035;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'app.url' => 'https://prospector.example.test',
        'agenda_v3035.redirect_base' => null,
        'agenda_v3035.google.client_id' => 'google-fake',
        'agenda_v3035.google.client_secret' => 'google-secret-fake',
        'agenda_v3035.microsoft.client_id' => 'ms-fake',
        'agenda_v3035.microsoft.client_secret' => 'ms-secret-fake',
        'agenda_v3035.auto_sync' => false,
    ]);
});

function agendaActorV3035(): User
{
    return User::factory()->create(['email_verified_at' => now(), 'commercial_role' => User::ROLE_MANAGER]);
}

/** @return array{int,int} */
function agendaSourceV3035(User $user, string $sharing = 'busy', string $provider = 'google'): array
{
    $a = (int) DB::table('ec_agenda_accounts')->insertGetId(['user_id' => $user->id, 'provider' => $provider, 'account_key' => hash('sha256', 'test-'.$user->id.'-'.$provider), 'label' => 'Conta privada', 'secret' => Crypt::encryptString(json_encode(['access' => 'fake-access', 'refresh' => 'fake-refresh', 'expires' => time() + 3600], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
    $c = (int) DB::table('ec_agenda_calendars')->insertGetId(['account_id' => $a, 'remote_key' => hash('sha256', 'cal1'), 'remote_id' => 'cal1', 'name' => 'Agenda privada', 'sharing' => $sharing, 'timezone' => TeamAgendaV3035::ZONE, 'synced_at' => now('UTC'), 'created_at' => now(), 'updated_at' => now()]);

    return [$a, $c];
}

it('creates authorized internal users with the database default manager while public registration remains closed', function (): void {
    $user = User::query()->create(['name' => 'Novo perfil', 'email' => 'novo-v3035@example.test', 'password' => 'password123']);
    expect($user->refresh()->commercial_role)->toBe(User::ROLE_MANAGER);
    $this->get('/register')->assertNotFound();
    Http::assertNothingSent();
});

it('preserves the HTTPS and local HTTP restrictions when validating OAuth return origins', function (): void {
    $agenda = app(TeamAgendaV3035::class);
    foreach ([
        'https://prospector.example.test' => true,
        'https://prospector.example.test/' => true,
        'http://localhost:8000' => true,
        'http://127.0.0.1:8000' => true,
        'http://prospector.example.test' => false,
        'http://localhost.example.test' => false,
        'https:///invalid' => false,
        '/relative' => false,
        'ftp://localhost' => false,
        'https://user:pass@prospector.example.test' => false,
        'https://prospector.example.test/subpath' => false,
        'https://prospector.example.test?x=1' => false,
        'https://prospector.example.test#fragment' => false,
    ] as $base => $allowed) {
        config(['agenda_v3035.redirect_base' => $base]);
        expect($agenda->ready('google'))->toBe($allowed)
            ->and($agenda->ready('microsoft'))->toBe($allowed);
    }
    config(['agenda_v3035.redirect_base' => 'https://prospector.example.test', 'agenda_v3035.google.client_secret' => '']);
    expect($agenda->ready('google'))->toBeFalse()
        ->and($agenda->ready('unknown'))->toBeFalse();
    Http::assertNothingSent();
});

it('protects the agenda and verifies delegated OAuth state without exchanging invalid codes', function (): void {
    $this->get(route('agenda.index'))->assertRedirect(route('login'));
    $unverified = User::factory()->unverified()->create();
    $this->actingAs($unverified)->get(route('agenda.index'))->assertRedirect();
    $user = agendaActorV3035();
    $this->actingAs($user)->get(route('agenda.index'))->assertOk()->assertSee('Agenda')->assertSee('Minhas conexões');
    $response = $this->post(route('agenda.connect', 'google'))->assertRedirect();
    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')->toContain('code_challenge_method=S256');
    $this->get(route('agenda.callback', ['provider' => 'google', 'state' => 'bad', 'code' => 'fake']))->assertRedirect(route('agenda.index'))->assertSessionHas('agenda_error');
    expect(DB::table('ec_agenda_accounts')->count())->toBe(0);
    Http::assertNothingSent();
});

it('connects Google through verified state and imports selected calendar events without public sharing by default', function (): void {
    $user = agendaActorV3035();
    $now = CarbonImmutable::now('UTC')->addHour();
    Http::fake(function (Request $request) use ($now) {
        $url = $request->url();
        if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
            expect($request->data())->toHaveKey('code_verifier');

            return Http::response(['access_token' => 'fake-google-access', 'refresh_token' => 'fake-google-refresh', 'expires_in' => 3600]);
        }
        if (str_starts_with($url, 'https://www.googleapis.com/calendar/v3/users/me/calendarList')) {
            return Http::response(['items' => [['id' => 'cal1', 'summary' => 'Trabalho', 'primary' => true, 'timeZone' => TeamAgendaV3035::ZONE]]]);
        }
        if (str_starts_with($url, 'https://www.googleapis.com/calendar/v3/calendars/cal1/events')) {
            return Http::response(['items' => [['id' => 'event1', 'summary' => 'Reunião comercial', 'start' => ['dateTime' => $now->toIso8601String()], 'end' => ['dateTime' => $now->addHour()->toIso8601String()]]]]);
        }
        throw new RuntimeException('Unexpected test URL');
    });
    $response = $this->actingAs($user)->post(route('agenda.connect', 'google'))->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->get(route('agenda.callback', ['provider' => 'google', 'state' => $query['state'], 'code' => 'fake']))->assertRedirect(route('agenda.index'))->assertSessionHas('agenda_ok');
    $account = DB::table('ec_agenda_accounts')->first();
    $calendar = DB::table('ec_agenda_calendars')->first();
    expect($account->secret)->not->toContain('fake-google-access')->and($calendar->sharing)->toBe('off');
    expect(DB::table('ec_agenda_events')->count())->toBe(0);
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'busy'])->assertRedirect();
    $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_ok');
    expect(DB::table('ec_agenda_events')->count())->toBe(1)->and(DB::table('ec_agenda_events')->value('title'))->toBe('Reunião comercial');
    $this->post(route('agenda.sync', $account->id))->assertRedirect();
    expect(DB::table('ec_agenda_events')->count())->toBe(1);
});

it('keeps private titles and personal calendars hidden and forbids managing another persons connection', function (): void {
    $owner = agendaActorV3035();
    $viewer = agendaActorV3035();
    [$account, $calendar] = agendaSourceV3035($owner);
    $now = CarbonImmutable::now('UTC');
    foreach ([['id' => 'a', 'title' => 'Título reservado', 'private' => false, 'busy' => true], ['id' => 'b', 'title' => 'Segredo privado', 'private' => true, 'busy' => true], ['id' => 'c', 'title' => 'Evento livre', 'private' => false, 'busy' => false]] as $event) {
        DB::table('ec_agenda_events')->insert(['calendar_id' => $calendar, 'remote_key' => hash('sha256', $event['id']), 'title' => $event['title'], 'starts_at' => $now->format('Y-m-d H:i:s'), 'ends_at' => $now->addHour()->format('Y-m-d H:i:s'), 'all_day' => false, 'private' => $event['private'], 'busy' => $event['busy']]);
    }
    $service = app(TeamAgendaV3035::class);
    $window = [$now->subHour(), $now->addHours(2)];
    expect(array_column($service->visible($viewer->id, ...$window), 'title'))->toBe(['Ocupado', 'Compromisso privado']);
    $this->actingAs($viewer)->post(route('agenda.sharing', $calendar), ['sharing' => 'details'])->assertNotFound();
    $this->post(route('agenda.disconnect', $account), ['confirm' => '1'])->assertNotFound();
    $this->post(route('agenda.sync', $account))->assertNotFound();
    $this->actingAs($owner)->post(route('agenda.sharing', $calendar), ['sharing' => 'details'])->assertRedirect();
    expect(array_column($service->visible($viewer->id, ...$window), 'title'))->toBe(['Título reservado', 'Compromisso privado']);
    $this->post(route('agenda.sharing', $calendar), ['sharing' => 'personal'])->assertRedirect();
    expect($service->visible($viewer->id, ...$window))->toBe([]);
    $this->post(route('agenda.disconnect', $account), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_events')->count())->toBe(0)->and(DB::table('ec_agenda_accounts')->count())->toBe(0);
    Http::assertNothingSent();
});

it('reads Microsoft calendarView and refuses unsafe pagination without replacing previous events', function (): void {
    $owner = agendaActorV3035();
    [$account, $calendar] = agendaSourceV3035($owner, 'details', 'microsoft');
    $date = CarbonImmutable::now('UTC')->addDay();
    $unsafe = false;
    Http::fake(function (Request $request) use ($date, &$unsafe) {
        if (str_starts_with($request->url(), 'https://graph.microsoft.com/v1.0/me/calendars?')) {
            return Http::response(['value' => [['id' => 'cal1', 'name' => 'Outlook', 'isDefaultCalendar' => true]]]);
        }
        if (str_starts_with($request->url(), 'https://graph.microsoft.com/v1.0/me/calendars/cal1/calendarView?')) {
            $event = ['id' => 'm1', 'subject' => 'Reunião Outlook', 'start' => ['dateTime' => $date->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'], 'end' => ['dateTime' => $date->addHour()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'], 'sensitivity' => 'normal', 'showAs' => 'busy'];

            return Http::response($unsafe ? ['value' => [], '@odata.nextLink' => 'https://example.invalid/steal'] : ['value' => [$event]]);
        }
        throw new RuntimeException('Unexpected test URL');
    });
    $service = app(TeamAgendaV3035::class);
    expect($service->sync($account, $owner->id))->toBe(0)->and(DB::table('ec_agenda_events')->value('title'))->toBe('Reunião Outlook');
    $unsafe = true;
    expect($service->sync($account, $owner->id))->toBe(1)->and(DB::table('ec_agenda_events')->count())->toBe(1)->and((bool) DB::table('ec_agenda_calendars')->where('id', $calendar)->value('sync_failed'))->toBeTrue();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'example.invalid'));
});

it('does not contact providers when the scheduled refresh has not been enabled', function (): void {
    $this->artisan('agenda:sincronizar')->assertSuccessful();
    Http::assertNothingSent();
});
