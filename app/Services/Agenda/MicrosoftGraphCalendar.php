<?php

namespace App\Services\Agenda;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

final class MicrosoftGraphCalendar
{
    private const ROOT = 'https://graph.microsoft.com/v1.0';

    private const SELECT = 'id,subject,start,end,changeKey,isOrganizer,organizer,type,isAllDay,isCancelled,isOnlineMeeting,onlineMeeting,location,responseStatus,attendees,bodyPreview';

    /** @return array{tenant:string,client:string,secret:string,redirect:string,key:string} */
    public function configuration(): array
    {
        $tenant = config('agenda_microsoft.tenant_id');
        $client = config('agenda_microsoft.client_id');
        $secret = config('agenda_microsoft.client_secret');
        $redirect = config('agenda_microsoft.redirect_uri');
        $uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD';
        if (! config('agenda_microsoft.enabled') || ! is_string($tenant) || ($tenant !== 'consumers' && preg_match($uuid, $tenant) !== 1) || ! is_string($client) || preg_match($uuid, $client) !== 1 || ! is_string($secret) || trim($secret) === '' || ! is_string($redirect) || strlen($redirect) > 2048 || filter_var($redirect, FILTER_VALIDATE_URL) === false) {
            throw new MicrosoftAgendaException('A conexão Microsoft precisa ser habilitada e configurada no servidor.');
        }
        $parts = parse_url($redirect);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || ($parts['path'] ?? '') !== '/agenda/microsoft/retorno' || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new MicrosoftAgendaException('Configure uma URL HTTPS exata de retorno Microsoft.');
        }

        $key = strtolower($tenant).'|'.strtolower($client).'|'.$redirect;
        if ($tenant === 'consumers') {
            $binding = $this->personalBinding();
            $key .= '|'.$binding['local'].'|'.$binding['microsoft'];
        }

        return ['tenant' => strtolower($tenant), 'client' => strtolower($client), 'secret' => $secret, 'redirect' => $redirect, 'key' => hash('sha256', $key)];
    }

    public function configured(): bool
    {
        try {
            $this->configuration();

            return true;
        } catch (MicrosoftAgendaException) {
            return false;
        }
    }

    /** @return array{local:string,microsoft:string} */
    private function personalBinding(): array
    {
        $local = config('agenda_microsoft.personal_local_email');
        $microsoft = config('agenda_microsoft.personal_microsoft_email');
        if (! is_string($local) || ! is_string($microsoft) || strlen($local) > 254 || strlen($microsoft) > 254 || filter_var($local, FILTER_VALIDATE_EMAIL) === false || filter_var($microsoft, FILTER_VALIDATE_EMAIL) === false) {
            throw new MicrosoftAgendaException('Configure os dois e-mails autorizados da conexão pessoal no servidor.');
        }

        return ['local' => strtolower($local), 'microsoft' => strtolower($microsoft)];
    }

    public function authorizedEmail(string $localEmail): string
    {
        $cfg = $this->configuration();
        if ($cfg['tenant'] !== 'consumers') {
            return strtolower($localEmail);
        }
        $binding = $this->personalBinding();
        if (strcasecmp($binding['local'], $localEmail) !== 0) {
            throw new MicrosoftAgendaException('Este usuário não está autorizado a conectar a conta Microsoft pessoal configurada.');
        }

        return $binding['microsoft'];
    }

    public function allowedEmail(string $localEmail): ?string
    {
        try {
            return $this->authorizedEmail($localEmail);
        } catch (MicrosoftAgendaException) {
            return null;
        }
    }

    public function authorizationUrl(string $state, string $verifier, string $email): string
    {
        $cfg = $this->configuration();
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return 'https://login.microsoftonline.com/'.$cfg['tenant'].'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => $cfg['client'], 'response_type' => 'code', 'response_mode' => 'query',
            'redirect_uri' => $cfg['redirect'], 'scope' => 'offline_access https://graph.microsoft.com/User.Read https://graph.microsoft.com/Calendars.ReadWrite',
            'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'login_hint' => $this->authorizedEmail($email), 'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string,string>  $grant
     * @return array{access_token:string,refresh_token:string,expires_at:int}
     */
    public function token(array $grant, ?string $oldRefresh = null): array
    {
        $cfg = $this->configuration();
        try {
            $res = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])->post('https://login.microsoftonline.com/'.$cfg['tenant'].'/oauth2/v2.0/token', $grant + [
                'client_id' => $cfg['client'], 'client_secret' => $cfg['secret'],
                'redirect_uri' => $cfg['redirect'], 'scope' => 'offline_access https://graph.microsoft.com/User.Read https://graph.microsoft.com/Calendars.ReadWrite',
            ]);
            $data = $res->json();
        } catch (Throwable) {
            throw new MicrosoftAgendaException('Não foi possível autenticar na Microsoft. Reconecte a conta.');
        }
        if (! $res->successful() || ! is_array($data)) {
            throw new MicrosoftAgendaException('Autorização Microsoft indisponível ou expirada. Reconecte a conta.');
        }
        $access = $data['access_token'] ?? null;
        $refresh = $data['refresh_token'] ?? $oldRefresh;
        $expires = $data['expires_in'] ?? null;
        $scope = $data['scope'] ?? '';
        $scopes = is_string($scope) ? explode(' ', strtolower($scope)) : [];
        $type = $data['token_type'] ?? '';
        if (! is_string($access) || $access === '' || strlen($access) > 100000 || ! is_string($refresh) || $refresh === '' || strlen($refresh) > 100000 || ! is_int($expires) || $expires < 60 || $expires > 86400 || ! is_string($type) || strtolower($type) !== 'bearer' || (! in_array('calendars.readwrite', $scopes, true) && ! in_array('https://graph.microsoft.com/calendars.readwrite', $scopes, true)) || (! in_array('user.read', $scopes, true) && ! in_array('https://graph.microsoft.com/user.read', $scopes, true))) {
            throw new MicrosoftAgendaException('A Microsoft não confirmou as permissões necessárias de calendário e perfil.');
        }

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_at' => time() + $expires];
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,string>  $headers
     */
    private function request(string $access, string $method, string $url, array $data = [], array $headers = []): Response
    {
        // URL is constructed by this client or validated by nextPage; redirects disabled.
        try {
            $request = Http::withToken($access)->acceptJson()->asJson()->connectTimeout(5)->timeout(20)->withOptions(['allow_redirects' => false])->withHeaders(['Prefer' => 'IdType="ImmutableId", outlook.timezone="UTC"'] + $headers);

            $response = match ($method) {
                'GET' => $data === [] ? $request->get($url) : $request->get($url, $data),
                'POST' => $request->post($url, $data),
                'PATCH' => $request->patch($url, $data),
                'DELETE' => $request->delete($url),
                default => throw new MicrosoftAgendaException('Operação Microsoft inválida.'),
            };

            return $response;
        } catch (Throwable) {
            throw new MicrosoftAgendaException('Não foi possível confirmar a resposta da Microsoft.');
        }
    }

    /** @return array<string,mixed> */
    private function object(Response $response): array
    {
        if (! $response->successful()) {
            throw new MicrosoftAgendaException('A Microsoft não concluiu a consulta (HTTP '.$response->status().'). Confira a conexão e as permissões.');
        }
        $data = $response->json();
        if (! is_array($data) || array_is_list($data)) {
            throw new MicrosoftAgendaException('Resposta Microsoft inválida.');
        }

        return self::stringKeys($data);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string,mixed>
     */
    private static function stringKeys(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                throw new MicrosoftAgendaException('Resposta Microsoft inválida.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /** @return array{id:string,email:string,aliases:list<string>} */
    public function identity(string $access, string $expectedEmail): array
    {
        $data = $this->object($this->request($access, 'GET', self::ROOT.'/me', ['$select' => 'id,mail,userPrincipalName']));
        $id = $data['id'] ?? null;
        $aliases = [];
        foreach (['mail', 'userPrincipalName'] as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) && strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                $aliases[] = strtolower($value);
            }
        }
        // Consumer Graph IDs are opaque and may not be UUIDs. Never use this ID as a URL or command.
        $pattern = $this->configuration()['tenant'] === 'consumers'
            ? '/\A[\x21-\x7e]{1,128}\z/D'
            : '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD';
        if (! is_string($id) || preg_match($pattern, $id) !== 1 || ! in_array(strtolower($expectedEmail), $aliases, true)) {
            throw new MicrosoftAgendaException('Use a conta Microsoft autorizada para o seu usuário no Prospector.');
        }

        return ['id' => $id, 'email' => strtolower($expectedEmail), 'aliases' => array_values(array_unique($aliases))];
    }

    public function supportsTeams(string $access): bool
    {
        $data = $this->object($this->request($access, 'GET', self::ROOT.'/me/calendar', ['$select' => 'canEdit,allowedOnlineMeetingProviders']));
        $providers = $data['allowedOnlineMeetingProviders'] ?? [];

        return ($data['canEdit'] ?? false) === true && is_array($providers) && in_array('teamsForBusiness', $providers, true);
    }

    /** @return list<array<string,mixed>> */
    public function list(string $access, string $start, string $end): array
    {
        $url = self::ROOT.'/me/calendarView';
        $query = ['startDateTime' => $start, 'endDateTime' => $end, '$select' => self::SELECT, '$top' => '100'];
        $events = [];
        $visited = [];
        for ($page = 0; $page < 8; $page++) {
            if (isset($visited[$url])) {
                throw new MicrosoftAgendaException('Paginação repetida; nenhum resultado parcial foi apresentado.');
            }
            $visited[$url] = true;
            $data = $this->object($this->request($access, 'GET', $url, $query));
            $rows = $data['value'] ?? null;
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new MicrosoftAgendaException('Lista de compromissos Microsoft incompleta.');
            }
            foreach ($rows as $row) {
                if (! is_array($row) || array_is_list($row)) {
                    throw new MicrosoftAgendaException('Compromisso Microsoft inválido.');
                }
                $id = MicrosoftMeetingData::eventId($row['id'] ?? null);
                $events[$id] = self::stringKeys($row);
            }
            if (! array_key_exists('@odata.nextLink', $data)) {
                return array_values($events);
            }
            $url = MicrosoftMeetingData::nextPage($data['@odata.nextLink']);
            $query = [];
        }
        throw new MicrosoftAgendaException('Há muitos compromissos neste período. Escolha um intervalo menor.');
    }

    /** @return array<string,mixed> */
    public function event(string $access, string $id): array
    {
        $data = $this->object($this->request($access, 'GET', self::ROOT.'/me/calendar/events/'.rawurlencode(MicrosoftMeetingData::eventId($id)), ['$select' => self::SELECT]));
        if (($data['id'] ?? null) !== $id) {
            throw new MicrosoftAgendaException('Identidade da reunião não confirmada. Atualize a agenda.');
        }

        return $data;
    }

    /** @param array<string,mixed> $data */
    public function create(string $access, array $data, string $transactionId): string
    {
        $response = $this->request($access, 'POST', self::ROOT.'/me/calendar/events', $data + ['transactionId' => $transactionId]);
        if ($response->status() !== 201) {
            throw new MicrosoftAgendaException('Criação não confirmada pela Microsoft (HTTP '.$response->status().').');
        }
        $event = $this->object($response);

        return MicrosoftMeetingData::eventId($event['id'] ?? null);
    }

    /** @param array<string,mixed> $data */
    public function update(string $access, string $id, array $data, string $changeKey): void
    {
        $response = $this->request($access, 'PATCH', self::ROOT.'/me/calendar/events/'.rawurlencode(MicrosoftMeetingData::eventId($id)), $data, ['If-Match' => 'W/"'.$changeKey.'"']);
        if ($response->status() !== 200) {
            throw new MicrosoftAgendaException('Alteração não confirmada pela Microsoft (HTTP '.$response->status().').');
        }
        $event = $this->object($response);
        if (($event['id'] ?? null) !== $id) {
            throw new MicrosoftAgendaException('Identidade da reunião alterada não confirmada.');
        }
    }

    public function cancel(string $access, string $id, string $comment, bool $hasAttendees, string $changeKey): void
    {
        $url = self::ROOT.'/me/calendar/events/'.rawurlencode(MicrosoftMeetingData::eventId($id));
        $headers = ['If-Match' => 'W/"'.$changeKey.'"'];
        $response = $hasAttendees ? $this->request($access, 'POST', $url.'/cancel', ['comment' => $comment], $headers) : $this->request($access, 'DELETE', $url, [], $headers);
        if ($response->status() !== ($hasAttendees ? 202 : 204)) {
            throw new MicrosoftAgendaException('Cancelamento não confirmado pela Microsoft (HTTP '.$response->status().').');
        }
    }
}
