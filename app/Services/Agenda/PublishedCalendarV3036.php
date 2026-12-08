<?php

namespace App\Services\Agenda;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as CalendarDate;
use Sabre\VObject\Reader;
use stdClass;

/** A read-only subscription. Never fetch arbitrary URLs or expose bearer links. */
final class PublishedCalendarV3036
{
    private const MAX_BYTES = 5_000_000;

    /** Exact allowlist; only published Outlook or private Google ICS paths. */
    public static function accepts(string $url): bool
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'], $parts['path']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $host = $parts['host'];
        $path = $parts['path'];
        if (! preg_match('/^\/[A-Za-z0-9._~%+@!=\/-]+$/D', $path) || preg_match('/%(?![0-9A-Fa-f]{2})/', $path)) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '' || $decoded === '.' || $decoded === '..' || preg_match('/[\x00-\x20\x7f\/%\\\\]/', $decoded) === 1) {
                return false;
            }
        }
        if (in_array($host, ['outlook.live.com', 'outlook.office.com', 'outlook.office365.com'], true)) {
            return preg_match('~^/owa/calendar/(?:[^/]+/){2,6}calendar\.ics$~D', $path) === 1;
        }

        return $host === 'calendar.google.com' && preg_match('~^/calendar/ical/[^/]+/private-[A-Za-z0-9_-]+/basic\.ics$~D', $path) === 1;
    }

    public function connect(int $ownerId, string $name, string $url): void
    {
        if (! self::accepts($url)) {
            throw new RuntimeException('Endereço ICS não permitido.');
        }
        // No download at registration. The owner must select sharing and explicitly sync.
        $lock = Cache::lock('ec-agenda-user:'.$ownerId, 1800);
        if (! $lock->get()) {
            throw new RuntimeException('Conexão em andamento.');
        }
        try {
            DB::transaction(function () use ($ownerId, $name, $url): void {
                // EC_ACCESS_USERS_V3038: reject stale requests after account removal.
                if (DB::table('users')->where('id', $ownerId)->where('commercial_role', 'manager')->whereNotNull('email_verified_at')->lockForUpdate()->first() === null) {
                    throw new RuntimeException('Conta interna indisponível.');
                }
                $key = hash('sha256', $url);
                $existing = DB::table('ec_agenda_accounts')->where('user_id', $ownerId)->where('provider', 'ics')->where('account_key', $key)->first();
                if ($existing !== null) {
                    // Idempotent: keep the original sharing decision.
                    return;
                }
                $count = DB::table('ec_agenda_accounts')->where('user_id', $ownerId)->where('provider', 'ics')->count();
                if ($count >= 20) {
                    throw new RuntimeException('Limite de calendários ICS atingido.');
                }
                $id = (int) DB::table('ec_agenda_accounts')->insertGetId(['user_id' => $ownerId, 'provider' => 'ics', 'account_key' => $key, 'label' => $name, 'secret' => Crypt::encryptString($url), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
                DB::table('ec_agenda_calendars')->insert(['account_id' => $id, 'remote_key' => hash('sha256', 'published-calendar'), 'remote_id' => 'published-calendar', 'name' => $name, 'timezone' => TeamAgendaV3035::ZONE, 'sharing' => 'off', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            });
        } finally {
            $lock->release();
        }
    }

    private function download(string $url): string
    {
        if (! self::accepts($url)) {
            throw new RuntimeException('Origem ICS inválida.');
        }
        // Do not follow redirects, cookies, proxy configuration, embedded URLs or attachments.
        $response = Http::withHeaders(['Accept' => 'text/calendar, application/octet-stream', 'Accept-Encoding' => 'identity'])
            ->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => 5, 'proxy' => '', 'decode_content' => false])->get($url);
        $stream = $response->toPsrResponse()->getBody();
        try {
            // A 206 or an explicit byte range is not a complete published calendar.
            if ($response->status() !== 200 || $response->header('Content-Range') !== '' || ! in_array(strtolower((string) $response->header('Content-Encoding')), ['', 'identity'], true)) {
                throw new RuntimeException('Calendário publicado indisponível.');
            }

            $body = self::readStream($stream);
            $length = $response->header('Content-Length');
            if ($length !== '' && (! ctype_digit($length) || (int) $length !== strlen($body))) {
                throw new RuntimeException('Leitura incompleta do calendário.');
            }

            return $body;
        } finally {
            $stream->close();
        }
    }

    private static function readStream(StreamInterface $stream): string
    {
        $body = '';
        $deadline = microtime(true) + 20;
        // Check EOF after each read, once per iteration. Read one extra byte to
        // detect an oversized response without rejecting exactly MAX_BYTES.
        do {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Limite de leitura do calendário excedido.');
            }
            $part = $stream->read(min(65536, self::MAX_BYTES - strlen($body) + 1));
            $eof = $stream->eof();
            if ($part === '' && ! $eof) {
                throw new RuntimeException('Leitura incompleta do calendário.');
            }
            $body .= $part;
            if (strlen($body) > self::MAX_BYTES || microtime(true) > $deadline) {
                throw new RuntimeException('Limite de leitura do calendário excedido.');
            }
        } while (! $eof);

        return $body;
    }

    // Sabre's VEvent is iterable without generic type information. These helpers
    // check the concrete type at runtime and use the explicit property accessor.
    private static function value(object $event, string $name): string
    {
        if (! $event instanceof VEvent) {
            throw new RuntimeException('Evento inválido.');
        }
        $node = $event->__get($name);

        return $node instanceof Property ? (string) $node : '';
    }

    private static function date(object $event, string $name, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (! $event instanceof VEvent) {
            throw new RuntimeException('Evento inválido.');
        }
        $node = $event->__get($name);

        return $node instanceof CalendarDate ? $node->getDateTime($zone) : null;
    }

    private static function privateEvent(object $event): bool
    {
        $class = strtoupper(self::value($event, 'CLASS'));
        $sensitivity = strtoupper(self::value($event, 'X-MICROSOFT-CDO-SENSITIVITY'));

        return ($class !== '' && $class !== 'PUBLIC') || in_array($sensitivity, ['1', '2', '3', 'PERSONAL', 'PRIVATE', 'CONFIDENTIAL'], true);
    }

    /** @return list<array{remote_key:string,title:string,starts_at:string,ends_at:string,all_day:bool,private:bool,busy:bool,meeting_url:?string}> */
    public static function parse(string $body, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $body = trim($body);
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        if (strlen($body) > self::MAX_BYTES || ! str_starts_with($body, 'BEGIN:VCALENDAR') || ! str_ends_with($body, 'END:VCALENDAR') || substr_count($body, 'BEGIN:VCALENDAR') !== 1) {
            throw new RuntimeException('Resposta não é um calendário ICS completo.');
        }
        $calendar = Reader::read($body);
        if (! $calendar instanceof VCalendar || $calendar->select('VFREEBUSY') !== [] || $calendar->select('VAVAILABILITY') !== []) {
            throw new RuntimeException('Formato de calendário não suportado.');
        }
        $raw = $calendar->select('VEVENT');
        if (count($raw) > 5000) {
            throw new RuntimeException('Calendário muito grande.');
        }
        $private = [];
        $recurring = [];
        foreach ($raw as $event) {
            if (! $event instanceof VEvent) {
                throw new RuntimeException('Evento inválido.');
            }
            $uid = self::value($event, 'UID');
            if ($uid === '' || strlen($uid) > 1024) {
                throw new RuntimeException('Identificador de evento inválido.');
            }
            if (self::privateEvent($event)) {
                $private[$uid] = true;
            }
            $rule = strtoupper(self::value($event, 'RRULE'));
            if ($rule !== '') {
                if (! preg_match('/(?:^|;)FREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)(?:;|$)/D', $rule) || preg_match('/(?:^|;)(BYSECOND|BYMINUTE|BYHOUR)=/', $rule)) {
                    throw new RuntimeException('Recorrência fora do limite suportado.');
                }
                $recurring[$uid] = true;
            }
            if ($event->select('RDATE') !== []) {
                $recurring[$uid] = true;
            }
            // Never trust an incoming synthetic property. Preserve only one validated
            // meeting destination in memory while Sabre expands the recurrence.
            $event->remove('X-EC-MEETING-LINK');
            $meeting = self::privateEvent($event) ? null : MeetingLinkV3037::extract([
                self::value($event, 'X-MICROSOFT-SKYPETEAMSMEETINGURL'),
                self::value($event, 'X-MICROSOFT-ONLINEMEETINGCONFLINK'),
                self::value($event, 'CONFERENCE'),
                self::value($event, 'URL'),
                self::value($event, 'LOCATION'),
                self::value($event, 'DESCRIPTION'),
                self::value($event, 'X-ALT-DESC'),
            ]);
            foreach (['ATTACH', 'DESCRIPTION', 'LOCATION', 'URL', 'CONFERENCE', 'ATTENDEE', 'ORGANIZER', 'VALARM', 'COMMENT', 'CONTACT', 'X-ALT-DESC', 'X-MICROSOFT-SKYPETEAMSMEETINGURL', 'X-MICROSOFT-ONLINEMEETINGCONFLINK'] as $field) {
                $event->remove($field);
            }
            if ($meeting !== null) {
                $event->__set('X-EC-MEETING-LINK', $meeting);
            }
        }
        if (count($recurring) > 80) {
            throw new RuntimeException('Calendário possui muitas séries recorrentes.');
        }
        $zone = new DateTimeZone(TeamAgendaV3035::ZONE);
        $utc = new DateTimeZone('UTC');
        $expanded = $calendar->expand($start->setTimezone($zone), $end->setTimezone($zone), $zone);
        $items = $expanded->select('VEVENT');
        if (count($items) > 10000) {
            throw new RuntimeException('Quantidade de eventos excedida.');
        }
        $rows = [];
        foreach ($items as $event) {
            if (! $event instanceof VEvent || strtoupper(self::value($event, 'STATUS')) === 'CANCELLED') {
                continue;
            }
            $uid = self::value($event, 'UID');
            $begin = self::date($event, 'DTSTART', $zone);
            $property = $event->__get('DTSTART');
            if ($begin === null || ! $property instanceof CalendarDate || $uid === '') {
                throw new RuntimeException('Data ou identificador inválido.');
            }
            $allDay = ! $property->hasTime();
            $finish = self::date($event, 'DTEND', $zone);
            if ($finish === null) {
                $duration = self::value($event, 'DURATION');
                $finish = $duration !== '' ? $begin->add(DateTimeParser::parseDuration($duration)) : ($allDay ? $begin->modify('+1 day') : $begin);
            }
            if ($finish <= $begin || $begin >= $end || $finish <= $start) {
                continue;
            }
            $isPrivate = isset($private[$uid]) || self::privateEvent($event);
            $busy = strtoupper(self::value($event, 'TRANSP')) !== 'TRANSPARENT' && strtoupper(self::value($event, 'X-MICROSOFT-CDO-BUSYSTATUS')) !== 'FREE';
            $recurrence = self::value($event, 'RECURRENCE-ID');
            // The calendar expansion supplies a recurrence ID for each instance; use start as a fallback.
            $key = hash('sha256', $uid."\0".($recurrence !== '' ? $recurrence : $begin->setTimezone($utc)->format('Y-m-d H:i:s')));
            $title = $isPrivate ? 'Compromisso privado' : mb_substr(MeetingLinkV3037::redactTitle(self::value($event, 'SUMMARY')), 0, 255);
            $meeting = self::value($event, 'X-EC-MEETING-LINK');
            $rows[$key] = ['remote_key' => $key, 'title' => $title, 'starts_at' => $begin->setTimezone($utc)->format('Y-m-d H:i:s'), 'ends_at' => $finish->setTimezone($utc)->format('Y-m-d H:i:s'), 'all_day' => $allDay, 'private' => $isPrivate, 'busy' => $busy, 'meeting_url' => ! $isPrivate && MeetingLinkV3037::accepts($meeting) ? $meeting : null];
        }

        return array_values($rows);
    }

    /** Called only from TeamAgenda's owner-checked, locked sync path. */
    public function sync(stdClass $account): int
    {
        $calendar = DB::table('ec_agenda_calendars')->where('account_id', $account->id)->where('sharing', '!=', 'off')->first();
        if ($calendar === null) {
            return 0;
        }
        $url = Crypt::decryptString((string) $account->secret);
        $window = TeamAgendaV3035::window();
        $events = self::parse($this->download($url), $window['start'], $window['end']);
        DB::transaction(function () use ($account, $calendar, $events): void {
            $current = DB::table('ec_agenda_calendars')->where('id', $calendar->id)->where('account_id', $account->id)->lockForUpdate()->first();
            if ($current === null || $current->sharing === 'off') {
                return;
            }
            // Replace only after a complete fetch and parse; failures preserve previous data.
            DB::table('ec_agenda_events')->where('calendar_id', $calendar->id)->delete();
            $linksReady = MeetingLinkV3037::schemaReady();
            foreach (array_chunk($events, 80) as $chunk) {
                DB::table('ec_agenda_events')->insert(array_map(static function (array $event) use ($calendar, $linksReady): array {
                    $meeting = $event['meeting_url'];
                    unset($event['meeting_url']);
                    if ($linksReady) {
                        $event['join_url_encrypted'] = $meeting === null ? null : Crypt::encryptString($meeting);
                    }

                    return $event + ['calendar_id' => (int) $calendar->id];
                }, $chunk));
            }
            DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['synced_at' => now('UTC'), 'sync_failed' => false, 'window_start' => null, 'window_end' => null]);
        });

        return 0;
    }
}
