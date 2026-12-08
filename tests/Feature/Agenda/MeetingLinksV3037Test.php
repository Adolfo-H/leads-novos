<?php

use App\Models\User;
use App\Services\Agenda\MeetingLinkV3037;
use App\Services\Agenda\PublishedCalendarV3036;
use App\Services\Agenda\TeamAgendaV3035;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['agenda_v3035.auto_sync' => false]);
});

function meetingFixtureV3037(string $events): string
{
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Prospector test//PT\r\n".str_replace("\n", "\r\n", trim($events))."\r\nEND:VCALENDAR\r\n";
}

it('recognizes direct Teams and Google Meet invitations and refuses arbitrary destinations', function (): void {
    $teams = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_test%40thread.v2/0?context=%7B%22Tid%22%3A%22test%22%7D';
    $personal = 'https://teams.live.com/meet/123456789?p=abc123';
    $google = 'https://meet.google.com/abc-defg-hij';
    foreach ([$teams, $personal, $google, 'https://teams.microsoft.com/meet/123456789?p=secret'] as $link) {
        expect(MeetingLinkV3037::accepts($link))->toBeTrue();
    }
    expect(MeetingLinkV3037::extract(['', 'Entre: '.$personal]))->toBe($personal);
    expect(MeetingLinkV3037::extract(['<a href="'.$google.'?authuser=0&amp;hs=1">Participar</a>']))->toBe($google.'?authuser=0&hs=1');
    expect(MeetingLinkV3037::extract([$google.' '.$personal]))->toBeNull();
    expect(MeetingLinkV3037::redactTitle('Reunião '.$google))->toBe('Reunião [link]');
    foreach ([
        'http://meet.google.com/abc-defg-hij', 'https://meet.google.com.evil.test/abc-defg-hij',
        'https://evil.test/meet/123', 'https://teams.live.com@evil.test/meet/123',
        'https://teams.live.com:443/meet/123', 'https://teams.microsoft.com/redirect?url=x',
        'https://teams.microsoft.com/l/meetup-join/%2e%2e/0', 'https://teams.microsoft.com/meet/123?p=%0d%0a',
        'https://calendar.google.com/calendar/ical/test/private-secret/basic.ics', 'javascript:alert(1)',
    ] as $link) {
        expect(MeetingLinkV3037::accepts($link))->toBeFalse();
        expect(MeetingLinkV3037::extract([$link]))->toBeNull();
    }
    Http::assertNothingSent();
});

it('extracts the links before recurring expansion and removes private and ambiguous links', function (): void {
    $body = meetingFixtureV3037(<<<'ICS'
        BEGIN:VEVENT
        UID:series@example.test
        DTSTAMP:20261201T120000Z
        DTSTART:20261207T120000Z
        DTEND:20261207T130000Z
        RRULE:FREQ=DAILY;COUNT=2
        SUMMARY:Reunião Teams
        DESCRIPTION:Entre em https://teams.live.com/meet/123456?p=opaque
        END:VEVENT
        BEGIN:VEVENT
        UID:google@example.test
        DTSTAMP:20261201T120000Z
        DTSTART:20261209T120000Z
        DTEND:20261209T130000Z
        SUMMARY:Reunião Google
        LOCATION:https://meet.google.com/abc-defg-hij
        DESCRIPTION:Texto integral não deve permanecer
        END:VEVENT
        BEGIN:VEVENT
        UID:private@example.test
        DTSTAMP:20261201T120000Z
        DTSTART:20261210T120000Z
        DTEND:20261210T130000Z
        CLASS:PRIVATE
        SUMMARY:Segredo privado
        URL:https://meet.google.com/xyz-abcd-efg
        END:VEVENT
        BEGIN:VEVENT
        UID:injected@example.test
        DTSTAMP:20261201T120000Z
        DTSTART:20261211T120000Z
        DTEND:20261211T130000Z
        SUMMARY:Evento sem URL válida
        X-EC-MEETING-LINK:https://meet.google.com/xyz-abcd-efg
        URL:https://example.test/redirect
        END:VEVENT
        ICS);
    $rows = collect(PublishedCalendarV3036::parse($body, CarbonImmutable::parse('2026-12-07', 'UTC'), CarbonImmutable::parse('2026-12-14', 'UTC')))->keyBy('starts_at');
    expect($rows)->toHaveCount(5);
    expect($rows['2026-12-07 12:00:00']['meeting_url'])->toBe('https://teams.live.com/meet/123456?p=opaque');
    expect($rows['2026-12-08 12:00:00']['meeting_url'])->toBe('https://teams.live.com/meet/123456?p=opaque');
    expect($rows['2026-12-09 12:00:00']['meeting_url'])->toBe('https://meet.google.com/abc-defg-hij');
    expect($rows['2026-12-10 12:00:00']['meeting_url'])->toBeNull()->and($rows['2026-12-10 12:00:00']['title'])->toBe('Compromisso privado');
    expect($rows['2026-12-11 12:00:00']['meeting_url'])->toBeNull();
    expect(json_encode($rows))->not->toContain('Texto integral')->not->toContain('Segredo privado')->not->toContain('example.test/redirect');
    Http::assertNothingSent();
});

it('imports Google secret ICS and restricts meeting links to fresh authorized events', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $feed = 'https://calendar.google.com/calendar/ical/team%40example.test/private-test-secret/basic.ics';
    $meeting = 'https://meet.google.com/abc-defg-hij';
    $now = CarbonImmutable::now('UTC')->addHour();
    $body = meetingFixtureV3037("BEGIN:VEVENT\nUID:meeting\nDTSTAMP:".$now->format('Ymd\THis\Z')."\nDTSTART:".$now->format('Ymd\THis\Z')."\nDTEND:".$now->addHour()->format('Ymd\THis\Z')."\nSUMMARY:Reunião de teste\nDESCRIPTION:Entrar ".$meeting."\nEND:VEVENT");
    $this->actingAs($owner)->post(route('agenda.connect-ics-v3036'), ['ics_name' => 'Google Comercial', 'ics_url' => $feed, 'ics_confirm' => '1'])->assertRedirect()->assertSessionHas('agenda_ok');
    $account = DB::table('ec_agenda_accounts')->sole();
    $calendar = DB::table('ec_agenda_calendars')->sole();
    expect($calendar->sharing)->toBe('off')->and((bool) $calendar->share_meeting_links)->toBeFalse();
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'details'])->assertRedirect();
    Http::fake([$feed => Http::response($body, 200)]);
    $this->post(route('agenda.sync', $account->id))->assertRedirect()->assertSessionHas('agenda_ok');
    $encrypted = DB::table('ec_agenda_events')->value('join_url_encrypted');
    expect($encrypted)->not->toContain($meeting)->and(Crypt::decryptString($encrypted))->toBe($meeting);
    $agenda = app(TeamAgendaV3035::class);
    $from = $now->subHour();
    $to = $now->addHours(2);
    expect($agenda->visible($owner->id, $from, $to)[0]['join_url'])->toBe($meeting);
    expect($agenda->visible($viewer->id, $from, $to)[0]['join_url'])->toBeNull();
    $url = route('agenda.index', ['week' => $now->setTimezone(TeamAgendaV3035::ZONE)->format('Y-m-d')]);
    $this->get($url)->assertOk()->assertSee('Entrar na reunião')->assertSee($meeting, false)->assertDontSee('private-test-secret');
    $this->actingAs($viewer)->get($url)->assertOk()->assertDontSee($meeting, false);
    $this->post(route('agenda.sharing', $calendar->id), ['sharing' => 'details', 'share_meeting_links' => '1'])->assertNotFound();
    $this->actingAs($owner)->post(route('agenda.sharing', $calendar->id), ['sharing' => 'details', 'share_meeting_links' => '1'])->assertRedirect();
    expect($agenda->visible($viewer->id, $from, $to)[0]['join_url'])->toBe($meeting);
    $this->actingAs($viewer)->get($url)->assertOk()->assertSee($meeting, false);
    DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['sync_failed' => true]);
    expect($agenda->visible($viewer->id, $from, $to)[0]['join_url'])->toBeNull();
    DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['sync_failed' => false]);
    DB::table('ec_agenda_events')->where('calendar_id', $calendar->id)->update(['private' => true]);
    expect($agenda->visible($owner->id, $from, $to)[0]['join_url'])->toBeNull();
    expect($agenda->visible($viewer->id, $from, $to)[0]['join_url'])->toBeNull();
    DB::table('ec_agenda_events')->where('calendar_id', $calendar->id)->update(['private' => false]);
    $this->actingAs($owner)->post(route('agenda.sharing', $calendar->id), ['sharing' => 'busy', 'share_meeting_links' => '1'])->assertRedirect();
    expect((bool) DB::table('ec_agenda_calendars')->where('id', $calendar->id)->value('share_meeting_links'))->toBeFalse();
    expect($agenda->visible($viewer->id, $from, $to)[0]['join_url'])->toBeNull();
    $this->post(route('agenda.disconnect', $account->id), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_events')->count())->toBe(0);
    Http::assertSentCount(1);
});
