<?php

use App\Models\User;
use App\Services\Agenda\PublishedCalendarV3036;
use App\Services\Agenda\TeamAgendaV3035;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\StreamInterface;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['agenda_v3035.auto_sync' => false]);
});

function icsFixtureV3036(string $events): string
{
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Prospector test//PT\r\n".str_replace("\n", "\r\n", trim($events))."\r\nEND:VCALENDAR\r\n";
}

it('restricts published calendar URLs to exact provider endpoints', function (): void {
    foreach ([
        'https://outlook.live.com/owa/calendar/a/b/c/calendar.ics',
        'https://outlook.office365.com/owa/calendar/a/b/calendar.ics',
        'https://calendar.google.com/calendar/ical/me%40example.test/private-abc123/basic.ics',
    ] as $url) {
        expect(PublishedCalendarV3036::accepts($url))->toBeTrue();
    }
    foreach ([
        'http://outlook.live.com/owa/calendar/a/b/calendar.ics',
        'https://outlook.live.com.evil.test/owa/calendar/a/b/calendar.ics',
        'https://outlook.live.com@127.0.0.1/owa/calendar/a/b/calendar.ics',
        'https://127.0.0.1/owa/calendar/a/b/calendar.ics',
        'https://outlook.live.com:443/owa/calendar/a/b/calendar.ics',
        'https://outlook.live.com/owa/calendar/a/../calendar.ics',
        'https://outlook.live.com/owa/calendar/a/%2e%2e/calendar.ics',
        'https://outlook.live.com/owa/calendar/a/%2f/calendar.ics',
        'https://outlook.live.com/owa/calendar/a/b/index.html',
        'https://outlook.live.com/owa/calendar/a/b/calendar.ics?secret=x',
        'https://calendar.google.com/calendar/ical/a/public/basic.ics',
    ] as $url) {
        expect(PublishedCalendarV3036::accepts($url))->toBeFalse();
    }
    Http::assertNothingSent();
});

it('bounds the response stream and detects incomplete reads without discarding valid EOF', function (): void {
    $read = new ReflectionMethod(PublishedCalendarV3036::class, 'readStream');
    expect($read->invoke(null, Utils::streamFor('calendar test')))->toBe('calendar test');
    expect($read->invoke(null, Utils::streamFor('')))->toBe('');
    $limit = str_repeat('x', 5_000_000);
    expect($read->invoke(null, Utils::streamFor($limit)))->toBe($limit);
    expect(fn () => $read->invoke(null, Utils::streamFor($limit.'x')))
        ->toThrow(RuntimeException::class, 'Limite de leitura do calendário excedido.');

    $lateEof = Mockery::mock(StreamInterface::class);
    $lateEof->shouldReceive('read')->twice()->andReturn('last chunk', '');
    $lateEof->shouldReceive('eof')->twice()->andReturn(false, true);
    expect($read->invoke(null, $lateEof))->toBe('last chunk');

    $incomplete = Mockery::mock(StreamInterface::class);
    $incomplete->shouldReceive('read')->once()->andReturn('');
    $incomplete->shouldReceive('eof')->once()->andReturn(false);
    expect(fn () => $read->invoke(null, $incomplete))
        ->toThrow(RuntimeException::class, 'Leitura incompleta do calendário.');
    Http::assertNothingSent();
});

it('expands recurring events, handles exclusions and masks private titles', function (): void {
    $body = icsFixtureV3036(<<<'ICS'
        BEGIN:VEVENT
        UID:series@example.test
        DTSTAMP:20261201T120000Z
        DTSTART;TZID=America/Sao_Paulo:20261207T090000
        DTEND;TZID=America/Sao_Paulo:20261207T100000
        RRULE:FREQ=DAILY;COUNT=3
        EXDATE;TZID=America/Sao_Paulo:20261208T090000
        SUMMARY:Reunião recorrente
        END:VEVENT
        BEGIN:VEVENT
        UID:private@example.test
        DTSTAMP:20261201T120000Z
        DTSTART:20261207T150000Z
        DTEND:20261207T160000Z
        CLASS:PRIVATE
        SUMMARY:Título confidencial
        DESCRIPTION:Não armazenar
        END:VEVENT
        BEGIN:VEVENT
        UID:day@example.test
        DTSTAMP:20261201T120000Z
        DTSTART;VALUE=DATE:20261210
        DTEND;VALUE=DATE:20261211
        SUMMARY:Dia inteiro
        END:VEVENT
        ICS);
    $rows = collect(PublishedCalendarV3036::parse($body, CarbonImmutable::parse('2026-12-07', 'America/Sao_Paulo'), CarbonImmutable::parse('2026-12-14', 'America/Sao_Paulo')))->keyBy('starts_at');
    expect($rows)->toHaveCount(4);
    expect($rows['2026-12-07 12:00:00']['title'])->toBe('Reunião recorrente');
    expect($rows['2026-12-09 12:00:00']['title'])->toBe('Reunião recorrente');
    expect($rows['2026-12-07 15:00:00']['title'])->toBe('Compromisso privado');
    expect($rows['2026-12-10 03:00:00']['all_day'])->toBeTrue();
    expect(json_encode($rows))->not->toContain('Título confidencial')->not->toContain('Não armazenar');
});

it('rejects invalid or unsupported calendars rather than silently clearing events', function (): void {
    $start = CarbonImmutable::parse('2026-12-07', 'UTC');
    $end = $start->addWeek();
    expect(fn () => PublishedCalendarV3036::parse('<html>Sign in</html>', $start, $end))->toThrow(RuntimeException::class);
    $bad = icsFixtureV3036("BEGIN:VEVENT\nUID:bad\nDTSTART:20261207T120000Z\nRRULE:FREQ=SECONDLY\nEND:VEVENT");
    expect(fn () => PublishedCalendarV3036::parse($bad, $start, $end))->toThrow(RuntimeException::class);
});

it('connects privately, syncs idempotently, preserves stale data and protects ownership', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $url = 'https://outlook.live.com/owa/calendar/test/opaque-secret/calendar.ics';
    $this->post(route('agenda.connect-ics-v3036'), ['ics_name' => 'Teams teste', 'ics_url' => $url, 'ics_confirm' => '1'])->assertRedirect(route('login'));
    $this->actingAs($owner)->post(route('agenda.connect-ics-v3036'), ['ics_name' => 'Teams teste', 'ics_url' => $url, 'ics_confirm' => '1'])->assertRedirect(route('agenda.index'))->assertSessionHas('agenda_ok');
    $this->post(route('agenda.connect-ics-v3036'), ['ics_name' => 'Teams teste', 'ics_url' => $url, 'ics_confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(1);
    $account = DB::table('ec_agenda_accounts')->first();
    $calendar = DB::table('ec_agenda_calendars')->first();
    expect($account->secret)->not->toContain('opaque-secret');
    expect(Crypt::decryptString($account->secret))->toBe($url);
    expect($calendar->sharing)->toBe('off');
    $this->get(route('agenda.index'))->assertOk()->assertDontSee('opaque-secret')->assertSee('Teams teste');
    $this->post(route('agenda.sync', $account->id))->assertRedirect();
    Http::assertNothingSent();
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'busy'])->assertRedirect();
    $now = CarbonImmutable::now('UTC')->addHour();
    $body = icsFixtureV3036("BEGIN:VEVENT\nUID:event1\nDTSTAMP:".$now->format('Ymd\THis\Z')."\nDTSTART:".$now->format('Ymd\THis\Z')."\nDTEND:".$now->addHour()->format('Ymd\THis\Z')."\nSUMMARY:Apresentação comercial\nEND:VEVENT");
    Http::fake([$url => Http::sequence()->push($body, 200, ['Content-Type' => 'text/calendar'])->push($body, 200)->push('', 302, ['Location' => 'https://evil.test/'])]);
    $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_ok');
    $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_ok');
    expect(DB::table('ec_agenda_events')->count())->toBe(1);
    expect(DB::table('ec_agenda_calendars')->where('id', $calendar->id)->value('window_end'))->toBeNull();
    $agenda = app(TeamAgendaV3035::class);
    $from = $now->subHour();
    $to = $now->addHours(2);
    expect(array_column($agenda->visible($viewer->id, $from, $to), 'title'))->toBe(['Ocupado']);
    $this->actingAs($viewer)->post(route('agenda.sync', $account->id))->assertNotFound();
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'details'])->assertNotFound();
    $this->actingAs($owner)->post(route('agenda.sharing', $calendar->id), ['sharing' => 'details'])->assertRedirect();
    expect(array_column($agenda->visible($viewer->id, $from, $to), 'title'))->toBe(['Apresentação comercial']);
    $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_error');
    expect(DB::table('ec_agenda_events')->count())->toBe(1)->and((bool) DB::table('ec_agenda_calendars')->where('id', $calendar->id)->value('sync_failed'))->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.test'));
    $this->post(route('agenda.disconnect', $account->id), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(0)->and(DB::table('ec_agenda_events')->count())->toBe(0);
});

it('reuses the agenda schema capability check during one page render', function (): void {
    $owner = User::factory()->create();
    Schema::shouldReceive('hasColumn')
        ->once()
        ->with('ec_agenda_events', 'join_url_encrypted')
        ->andReturn(true);
    Schema::shouldReceive('hasColumn')
        ->once()
        ->with('ec_agenda_calendars', 'share_meeting_links')
        ->andReturn(true);

    $this->actingAs($owner)->get(route('agenda.index'))->assertOk();
});

it('separates agenda operation budgets without removing the sync rate limit', function (): void {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $url = 'https://outlook.live.com/owa/calendar/test/throttle-test/calendar.ics';
    $params = ['ics_name' => 'Agenda limite', 'ics_url' => $url, 'ics_confirm' => '1'];

    // Registration is idempotent and consumes only the connection budget.
    $this->post(route('agenda.connect-ics-v3036'), $params)->assertRedirect()->assertSessionHas('agenda_ok');
    $this->post(route('agenda.connect-ics-v3036'), $params)->assertRedirect()->assertSessionHas('agenda_ok');
    $account = DB::table('ec_agenda_accounts')->first();
    $calendar = DB::table('ec_agenda_calendars')->first();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(1);
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'off'])->assertRedirect();

    // Disabled calendars do not call external services. Real route middleware
    // remains active: exactly five sync requests per minute are allowed.
    for ($i = 0; $i < 5; $i++) {
        $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_ok');
    }
    $this->post(route('agenda.sync', $account->id))->assertStatus(429);

    // Sync exhaustion must not prevent privacy changes or disconnection.
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'off'])->assertRedirect();
    $this->post(route('agenda.disconnect', $account->id), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves the previous calendar on partial or length-divergent HTTP responses', function (int $status, array $headers): void {
    $owner = User::factory()->create();
    $url = 'https://outlook.live.com/owa/calendar/test/partial-test/calendar.ics';
    app(PublishedCalendarV3036::class)->connect($owner->id, 'Agenda teste', $url);
    $account = DB::table('ec_agenda_accounts')->first();
    $calendar = DB::table('ec_agenda_calendars')->first();
    DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['sharing' => 'details']);
    $now = CarbonImmutable::now('UTC')->addHour();
    $body = icsFixtureV3036("BEGIN:VEVENT\nUID:event-audit07\nDTSTAMP:".$now->format('Ymd\THis\Z')."\nDTSTART:".$now->format('Ymd\THis\Z')."\nDTEND:".$now->addHour()->format('Ymd\THis\Z')."\nSUMMARY:Preservar evento\nEND:VEVENT");
    $empty = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Prospector test//PT\r\nEND:VCALENDAR\r\n";
    Http::fake([$url => Http::sequence()->push($body, 200)->push($empty, $status, $headers)->push($empty, 200)]);
    $agenda = app(TeamAgendaV3035::class);
    $agenda->sync((int) $account->id, $owner->id);
    expect(DB::table('ec_agenda_events')->count())->toBe(1);
    $previous = DB::table('ec_agenda_events')->first();
    expect(fn () => $agenda->sync((int) $account->id, $owner->id))->toThrow(RuntimeException::class);
    expect(DB::table('ec_agenda_events')->count())->toBe(1)
        ->and(DB::table('ec_agenda_events')->first()->id)->toBe($previous->id)
        ->and((bool) DB::table('ec_agenda_calendars')->where('id', $calendar->id)->value('sync_failed'))->toBeTrue();
    // A genuinely complete, empty calendar still removes the old imported copies.
    $agenda->sync((int) $account->id, $owner->id);
    expect(DB::table('ec_agenda_events')->count())->toBe(0)
        ->and((bool) DB::table('ec_agenda_calendars')->where('id', $calendar->id)->value('sync_failed'))->toBeFalse();
})->with([
    'partial status' => [206, []],
    'unexpected range' => [200, ['Content-Range' => 'bytes 0-79/1000']],
    'wrong length' => [200, ['Content-Length' => '9999']],
]);
