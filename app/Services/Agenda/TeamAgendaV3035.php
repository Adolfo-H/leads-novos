<?php

namespace App\Services\Agenda;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use stdClass;
use Throwable;

/** Read-only delegated calendar integration; never creates or edits provider events. */
final class TeamAgendaV3035
{
    public const ZONE = 'America/Sao_Paulo';

    public const PROVIDERS = ['google' => 'Google Calendar', 'microsoft' => 'Outlook / Microsoft 365'];

    public const SHARING = ['off' => 'Não sincronizar', 'personal' => 'Somente eu', 'busy' => 'Equipe: somente horários ocupados', 'details' => 'Equipe: títulos e horários'];

    public function redirectUri(string $provider): string
    {
        return rtrim((string) (config('agenda_v3035.redirect_base') ?: config('app.url')), '/').'/agenda/conectar/'.$provider.'/retorno';
    }

    public function ready(string $provider): bool
    {
        $base = (string) (config('agenda_v3035.redirect_base') ?: config('app.url'));
        $parts = parse_url($base);

        return isset(self::PROVIDERS[$provider]) && filled(config('agenda_v3035.'.$provider.'.client_id'))
            && filled(config('agenda_v3035.'.$provider.'.client_secret')) && is_array($parts)
            && ! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']) && in_array($parts['path'] ?? '', ['', '/'], true)
            && (($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true)));
    }

    private function scope(string $provider): string
    {
        return $provider === 'google' ? 'https://www.googleapis.com/auth/calendar.readonly' : 'offline_access https://graph.microsoft.com/Calendars.Read https://graph.microsoft.com/Calendars.Read.Shared';
    }

    public function authorizationUrl(string $provider, string $state, string $verifier): string
    {
        $this->assertReady($provider);
        $query = [
            'client_id' => (string) config('agenda_v3035.'.$provider.'.client_id'),
            'redirect_uri' => $this->redirectUri($provider), 'response_type' => 'code',
            'scope' => $this->scope($provider), 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($provider === 'google') {
            $query += ['access_type' => 'offline', 'prompt' => 'consent select_account'];
        } else {
            $query += ['response_mode' => 'query', 'prompt' => 'select_account'];
        }
        $base = $provider === 'google' ? 'https://accounts.google.com/o/oauth2/v2/auth' : 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize';

        return $base.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function assertReady(string $provider): void
    {
        if (! $this->ready($provider)) {
            throw new RuntimeException('Provedor ainda não configurado. Confira as credenciais e a URL HTTPS.');
        }
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(5)->timeout(20)->withOptions(['allow_redirects' => false]);
    }

    /** @param array<string,string> $parameters
     * @return array<string,mixed>
     */
    private function token(string $provider, array $parameters): array
    {
        $this->assertReady($provider);
        $url = $provider === 'google' ? 'https://oauth2.googleapis.com/token' : 'https://login.microsoftonline.com/common/oauth2/v2.0/token';
        $response = $this->client()->asForm()->post($url, $parameters + [
            'client_id' => (string) config('agenda_v3035.'.$provider.'.client_id'),
            'client_secret' => (string) config('agenda_v3035.'.$provider.'.client_secret'),
        ]);
        $value = $response->json();
        if (! $response->successful() || ! is_array($value) || ! is_string($value['access_token'] ?? null) || $value['access_token'] === '') {
            throw new RuntimeException('Autorização recusada ou expirada. Reconecte a conta.');
        }

        return $value;
    }

    /** @param array<string,mixed> $value
     * @return array{access:string,refresh:string,expires:int}
     */
    private function credentials(array $value, string $oldRefresh = ''): array
    {
        $refresh = $value['refresh_token'] ?? $oldRefresh;
        if (! is_string($refresh) || $refresh === '') {
            throw new RuntimeException('A autorização não concedeu renovação. Reconecte e aceite o acesso.');
        }

        return ['access' => (string) $value['access_token'], 'refresh' => $refresh, 'expires' => time() + max(60, min(86400, (int) ($value['expires_in'] ?? 3600)))];
    }

    /** @param array<string,mixed> $secret */
    private function seal(array $secret): string
    {
        return Crypt::encryptString(json_encode($secret, JSON_THROW_ON_ERROR));
    }

    private function access(stdClass $account): string
    {
        $secret = json_decode(Crypt::decryptString((string) $account->secret), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($secret) || ! is_string($secret['access'] ?? null) || ! is_string($secret['refresh'] ?? null)) {
            throw new RuntimeException('Conexão inválida. Reconecte a conta.');
        }
        if ((int) ($secret['expires'] ?? 0) > time() + 90) {
            return $secret['access'];
        }
        $params = ['grant_type' => 'refresh_token', 'refresh_token' => $secret['refresh']];
        if ($account->provider === 'microsoft') {
            $params['scope'] = $this->scope('microsoft');
        }
        $fresh = $this->credentials($this->token((string) $account->provider, $params), $secret['refresh']);
        DB::table('ec_agenda_accounts')->where('id', $account->id)->update(['secret' => $this->seal($fresh), 'updated_at' => now('UTC')]);

        return $fresh['access'];
    }

    /** Validate pagination destinations before transmitting any bearer token.
     * @param  array<string,mixed>  $query
     * @return array<string,mixed>
     */
    private function get(string $provider, string $url, string $access, array $query = []): array
    {
        $parts = parse_url($url);
        $host = $provider === 'google' ? 'www.googleapis.com' : 'graph.microsoft.com';
        $prefix = $provider === 'google' ? '/calendar/v3/' : '/v1.0/me/';
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment']) || ! str_starts_with((string) ($parts['path'] ?? ''), $prefix)) {
            throw new RuntimeException('Endereço de paginação inválido.');
        }
        $response = $this->client()->withToken($access)->withHeaders(['Prefer' => 'outlook.timezone="UTC"'])->get($url, $query);
        $value = $response->json();
        if (! $response->successful() || ! is_array($value)) {
            throw new RuntimeException('Consulta à agenda recusada ou indisponível.');
        }

        return $value;
    }

    /** @param array<string,mixed> $query
     * @return list<array<string,mixed>>
     */
    private function pages(string $provider, string $url, string $access, array $query): array
    {
        $rows = [];
        $nextUrl = $url;
        $nextQuery = $query;
        for ($page = 0; $page < 30; $page++) {
            $body = $this->get($provider, $nextUrl, $access, $nextQuery);
            $items = $body[$provider === 'google' ? 'items' : 'value'] ?? null;
            if ($items === null && $provider === 'google' && isset($body['kind'])) {
                $items = [];
            }
            if (! is_array($items)) {
                throw new RuntimeException('Lista de agenda inválida.');
            }
            foreach ($items as $item) {
                if (! is_array($item) || count($rows) >= 10000) {
                    throw new RuntimeException('Limite de agenda excedido.');
                }
                $rows[] = $item;
            }
            $next = $body[$provider === 'google' ? 'nextPageToken' : '@odata.nextLink'] ?? null;
            if ($next === null || $next === '') {
                return $rows;
            }
            if (! is_string($next)) {
                throw new RuntimeException('Paginação de agenda inválida.');
            }
            $nextUrl = $provider === 'google' ? $url : $next;
            $nextQuery = $provider === 'google' ? array_replace($query, ['pageToken' => $next]) : [];
        }
        throw new RuntimeException('Agenda excedeu o limite de páginas; não será importada parcialmente.');
    }

    /** @return list<array<string,mixed>> */
    private function calendars(string $provider, string $access): array
    {
        return $provider === 'google'
            ? $this->pages('google', 'https://www.googleapis.com/calendar/v3/users/me/calendarList', $access, ['maxResults' => 250, 'minAccessRole' => 'reader', 'fields' => 'kind,nextPageToken,items(id,summary,primary,timeZone,deleted)'])
            : $this->pages('microsoft', 'https://graph.microsoft.com/v1.0/me/calendars', $access, ['$select' => 'id,name,isDefaultCalendar,owner', '$top' => 100]);
    }

    /** @param list<array<string,mixed>> $calendars */
    private function saveCalendars(int $accountId, string $provider, array $calendars): void
    {
        $seen = [];
        foreach ($calendars as $calendar) {
            $id = $calendar['id'] ?? null;
            if (! is_string($id) || $id === '' || ($calendar['deleted'] ?? false)) {
                continue;
            }
            $key = hash('sha256', $id);
            $seen[] = $key;
            $name = mb_substr((string) ($calendar[$provider === 'google' ? 'summary' : 'name'] ?? 'Agenda'), 0, 255);
            $zone = (string) ($calendar['timeZone'] ?? self::ZONE);
            if (! in_array($zone, timezone_identifiers_list(), true) && $zone !== 'UTC') {
                $zone = self::ZONE;
            }
            $existing = DB::table('ec_agenda_calendars')->where('account_id', $accountId)->where('remote_key', $key)->first();
            $data = ['remote_id' => $id, 'name' => $name, 'timezone' => $zone, 'updated_at' => now('UTC')];
            if ($existing === null) {
                DB::table('ec_agenda_calendars')->insert($data + ['account_id' => $accountId, 'remote_key' => $key, 'sharing' => 'off', 'created_at' => now('UTC')]);
            } else {
                DB::table('ec_agenda_calendars')->where('id', $existing->id)->update($data);
            }
        }
        // Only after a complete list: revoke local access to calendars no longer granted.
        DB::table('ec_agenda_calendars')->where('account_id', $accountId)->whereNotIn('remote_key', $seen)->delete();
    }

    public function connect(int $userId, string $provider, string $code, string $verifier): void
    {
        $params = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri($provider), 'code_verifier' => $verifier];
        if ($provider === 'microsoft') {
            $params['scope'] = $this->scope($provider);
        }
        $secret = $this->credentials($this->token($provider, $params));
        $calendars = $this->calendars($provider, $secret['access']);
        $primary = null;
        foreach ($calendars as $calendar) {
            if (($calendar[$provider === 'google' ? 'primary' : 'isDefaultCalendar'] ?? false) === true && is_string($calendar['id'] ?? null)) {
                $primary = $calendar;
                break;
            }
        }
        if ($primary === null && $provider === 'microsoft') {
            $primary = $this->get($provider, 'https://graph.microsoft.com/v1.0/me/calendar', $secret['access'], ['$select' => 'id,name,owner']);
        }
        if (! is_string($primary['id'] ?? null) || $primary['id'] === '') {
            throw new RuntimeException('Não foi possível identificar a agenda principal da conta.');
        }
        $key = hash('sha256', $primary['id']);
        $label = mb_substr((string) ($provider === 'google' ? $primary['id'] : ($primary['owner']['address'] ?? $primary['name'] ?? 'Conta Microsoft')), 0, 255);
        $lock = Cache::lock('ec-agenda-user:'.$userId, 1800);
        if (! $lock->get()) {
            throw new RuntimeException('Conexão já em andamento.');
        }
        try {
            DB::transaction(function () use ($userId, $provider, $key, $label, $secret, $calendars): void {
                $row = DB::table('ec_agenda_accounts')->where('user_id', $userId)->where('provider', $provider)->where('account_key', $key)->first();
                $data = ['label' => $label, 'secret' => $this->seal($secret), 'updated_at' => now('UTC')];
                if ($row === null) {
                    $id = (int) DB::table('ec_agenda_accounts')->insertGetId($data + ['user_id' => $userId, 'provider' => $provider, 'account_key' => $key, 'created_at' => now('UTC')]);
                } else {
                    $id = (int) $row->id;
                    DB::table('ec_agenda_accounts')->where('id', $id)->update($data);
                }
                $this->saveCalendars($id, $provider, $calendars);
            });
        } finally {
            $lock->release();
        }
    }

    /** @return array{start:CarbonImmutable,end:CarbonImmutable} */
    public static function window(): array
    {
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();

        return ['start' => $today->subDays(30)->utc(), 'end' => $today->addDays(91)->utc()];
    }

    /** @param array<string,mixed> $event
     * @return array<string,mixed>|null
     */
    public static function normalize(string $provider, array $event, string $zone): ?array
    {
        $id = $event['id'] ?? null;
        if (! is_string($id) || $id === '' || ($event['status'] ?? '') === 'cancelled' || ($event['isCancelled'] ?? false)) {
            return null;
        }
        $start = $event['start'] ?? null;
        $end = $event['end'] ?? null;
        if (! is_array($start) || ! is_array($end)) {
            throw new RuntimeException('Evento sem período válido.');
        }
        $allDay = $provider === 'google' ? isset($start['date']) : (bool) ($event['isAllDay'] ?? false);
        $s = $start['dateTime'] ?? $start['date'] ?? null;
        $e = $end['dateTime'] ?? $end['date'] ?? null;
        if (! is_string($s) || ! is_string($e) || ! preg_match('/^\d{4}-\d{2}-\d{2}(?:T|$)/D', $s) || ! preg_match('/^\d{4}-\d{2}-\d{2}(?:T|$)/D', $e)) {
            throw new RuntimeException('Data de evento inválida.');
        }
        // For Graph calendarView we request UTC. Google date-only events belong to the calendar zone.
        if ($provider === 'microsoft' && (($start['timeZone'] ?? 'UTC') !== 'UTC' || ($end['timeZone'] ?? 'UTC') !== 'UTC')) {
            throw new RuntimeException('Fuso de horário Microsoft não confirmado.');
        }
        $startAt = CarbonImmutable::parse($s, $provider === 'microsoft' ? 'UTC' : $zone)->utc();
        $endAt = CarbonImmutable::parse($e, $provider === 'microsoft' ? 'UTC' : $zone)->utc();
        if ($endAt <= $startAt) {
            return null;
        }
        $private = $provider === 'google' ? in_array($event['visibility'] ?? '', ['private', 'confidential'], true) : in_array($event['sensitivity'] ?? '', ['private', 'personal', 'confidential'], true);
        $busy = $provider === 'google' ? ($event['transparency'] ?? '') !== 'transparent' : ($event['showAs'] ?? '') !== 'free';
        $title = $private ? 'Compromisso privado' : mb_substr(trim((string) ($event[$provider === 'google' ? 'summary' : 'subject'] ?? 'Compromisso')) ?: 'Compromisso', 0, 255);

        return ['remote_key' => hash('sha256', $id), 'title' => $title, 'starts_at' => $startAt->format('Y-m-d H:i:s'), 'ends_at' => $endAt->format('Y-m-d H:i:s'), 'all_day' => $allDay, 'private' => $private, 'busy' => $busy];
    }

    /** @return list<array<string,mixed>> */
    private function events(stdClass $calendar, string $provider, string $access, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $id = rawurlencode((string) $calendar->remote_id);
        if ($provider === 'google') {
            $rows = $this->pages($provider, 'https://www.googleapis.com/calendar/v3/calendars/'.$id.'/events', $access, ['timeMin' => $start->toIso8601String(), 'timeMax' => $end->toIso8601String(), 'singleEvents' => 'true', 'showDeleted' => 'false', 'maxResults' => 2500, 'fields' => 'kind,nextPageToken,items(id,summary,start,end,status,visibility,transparency)']);
        } else {
            $rows = $this->pages($provider, 'https://graph.microsoft.com/v1.0/me/calendars/'.$id.'/calendarView', $access, ['startDateTime' => $start->toIso8601String(), 'endDateTime' => $end->toIso8601String(), '$select' => 'id,subject,start,end,isAllDay,isCancelled,sensitivity,showAs', '$top' => 250]);
        }
        $events = [];
        foreach ($rows as $event) {
            $normalized = self::normalize($provider, $event, (string) $calendar->timezone);
            if ($normalized !== null && $normalized['starts_at'] < $end->format('Y-m-d H:i:s') && $normalized['ends_at'] > $start->format('Y-m-d H:i:s')) {
                $events[(string) $normalized['remote_key']] = $normalized + ['calendar_id' => (int) $calendar->id];
            }
        }

        return array_values($events);
    }

    /** Sync a single authorized account. Failed sources are never replaced by partial data. */
    public function sync(int $accountId, int $ownerId): int
    {
        $lock = Cache::lock('ec-agenda-user:'.$ownerId, 1800);
        if (! $lock->get()) {
            throw new RuntimeException('Sincronização já em andamento.');
        }
        try {
            $account = DB::table('ec_agenda_accounts')->where('id', $accountId)->where('user_id', $ownerId)
                ->whereIn('user_id', DB::table('users')->where('commercial_role', 'manager')->whereNotNull('email_verified_at')->select('id'))->first();
            if ($account === null) {
                throw new RuntimeException('Conta não encontrada.');
            }
            $access = $this->access($account);
            $provider = (string) $account->provider;
            $calendars = $this->calendars($provider, $access);
            DB::transaction(function () use ($accountId, $ownerId, $provider, $calendars): void {
                if (! DB::table('ec_agenda_accounts')->where('id', $accountId)->where('user_id', $ownerId)->lockForUpdate()->first()) {
                    throw new RuntimeException('Conta desconectada.');
                }
                $this->saveCalendars($accountId, $provider, $calendars);
            });
            $window = self::window();
            $failures = 0;
            foreach (DB::table('ec_agenda_calendars')->where('account_id', $accountId)->where('sharing', '!=', 'off')->get() as $calendar) {
                try {
                    $events = $this->events($calendar, $provider, $access, $window['start'], $window['end']);
                    DB::transaction(function () use ($calendar, $events, $window): void {
                        $current = DB::table('ec_agenda_calendars')->where('id', $calendar->id)->lockForUpdate()->first();
                        if ($current === null || $current->sharing === 'off') {
                            return;
                        }
                        DB::table('ec_agenda_events')->where('calendar_id', $calendar->id)->delete();
                        foreach (array_chunk($events, 80) as $chunk) {
                            DB::table('ec_agenda_events')->insert($chunk);
                        }
                        DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['synced_at' => now('UTC'), 'window_start' => $window['start']->format('Y-m-d H:i:s'), 'window_end' => $window['end']->format('Y-m-d H:i:s'), 'sync_failed' => false]);
                    });
                } catch (Throwable) {
                    DB::table('ec_agenda_calendars')->where('id', $calendar->id)->update(['sync_failed' => true]);
                    $failures++;
                }
            }

            return $failures;
        } catch (Throwable $exception) {
            // All messages are sanitized by the calling controller/command; never report token responses.
            DB::table('ec_agenda_calendars')->where('account_id', $accountId)->where('sharing', '!=', 'off')->whereIn('account_id', DB::table('ec_agenda_accounts')->where('user_id', $ownerId)->select('id'))->update(['sync_failed' => true]);
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /** @return list<array{title:string,owner:string,start:string,end:string,all_day:bool,stale:bool}> */
    public function visible(int $viewer, CarbonImmutable $start, CarbonImmutable $end, ?int $person = null): array
    {
        $query = DB::table('ec_agenda_events as e')->join('ec_agenda_calendars as c', 'c.id', '=', 'e.calendar_id')->join('ec_agenda_accounts as a', 'a.id', '=', 'c.account_id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('u.commercial_role', 'manager')->whereNotNull('u.email_verified_at')->where('c.sharing', '!=', 'off')
            ->where('e.starts_at', '<', $end->utc()->format('Y-m-d H:i:s'))->where('e.ends_at', '>', $start->utc()->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($viewer): void {
                $q->where('a.user_id', $viewer)->orWhere(function ($shared): void {
                    $shared->whereIn('c.sharing', ['busy', 'details'])->where('e.busy', true);
                });
            });
        if ($person !== null) {
            $query->where('a.user_id', $person);
        }
        $rows = $query->orderBy('e.starts_at')->orderBy('e.id')->limit(10001)->get(['e.title', 'e.starts_at', 'e.ends_at', 'e.all_day', 'e.private', 'a.user_id', 'u.name', 'c.sharing', 'c.sync_failed', 'c.synced_at']);
        if ($rows->count() > 10000) {
            throw new RuntimeException('Muitos eventos. Filtre por responsável.');
        }
        $result = [];
        foreach ($rows as $row) {
            $title = $row->private ? 'Compromisso privado' : (((int) $row->user_id === $viewer || $row->sharing === 'details') ? (string) $row->title : 'Ocupado');
            $result[] = ['title' => $title, 'owner' => (string) $row->name, 'start' => (string) $row->starts_at, 'end' => (string) $row->ends_at, 'all_day' => (bool) $row->all_day, 'stale' => (bool) $row->sync_failed || $row->synced_at === null || CarbonImmutable::parse((string) $row->synced_at, 'UTC')->lt(CarbonImmutable::now('UTC')->subHours(2))];
        }

        return $result;
    }
}
