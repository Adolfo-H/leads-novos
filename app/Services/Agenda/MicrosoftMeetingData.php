<?php

namespace App\Services\Agenda;

use DateTimeImmutable;
use DateTimeZone;

final class MicrosoftMeetingData
{
    public const ZONE = 'America/Sao_Paulo';

    public static function eventId(mixed $value): string
    {
        if (! is_string($value) || preg_match('~\A[A-Za-z0-9+/=_-]{1,1024}\z~D', $value) !== 1) {
            throw new MicrosoftAgendaException('Identificador de reunião inválido. Atualize a agenda.');
        }

        return $value;
    }

    public static function text(mixed $value, int $limit = 250): string
    {
        return is_string($value) ? mb_substr($value, 0, $limit) : '';
    }

    public static function localDate(string $value, string $format): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone(self::ZONE));
        if ($date === false || $date->format($format) !== $value) {
            throw new MicrosoftAgendaException('Data ou horário inválido.');
        }

        return $date;
    }

    /** @return array{start: array{dateTime:string,timeZone:string},end: array{dateTime:string,timeZone:string}} */
    public static function times(string $start, string $end): array
    {
        $from = self::localDate($start, 'Y-m-d\TH:i');
        $to = self::localDate($end, 'Y-m-d\TH:i');
        $seconds = $to->getTimestamp() - $from->getTimestamp();
        if ($seconds <= 0 || $seconds > 86400) {
            throw new MicrosoftAgendaException('A reunião deve terminar depois do início e durar no máximo 24 horas.');
        }
        $utc = new DateTimeZone('UTC');

        return [
            'start' => ['dateTime' => $from->setTimezone($utc)->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $to->setTimezone($utc)->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
        ];
    }

    /** @return list<array{emailAddress:array{address:string},type:string}> */
    public static function attendees(string $required, string $optional, string $owner): array
    {
        $out = [];
        foreach (['required' => $required, 'optional' => $optional] as $type => $input) {
            $emails = preg_split('/[\s,;]+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY);
            if ($emails === false) {
                throw new MicrosoftAgendaException('Lista de convidados inválida.');
            }
            foreach ($emails as $email) {
                $email = strtolower($email);
                if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new MicrosoftAgendaException('Informe somente endereços de e-mail válidos, separados por vírgula ou linha.');
                }
                if ($email === strtolower($owner)) {
                    throw new MicrosoftAgendaException('Não inclua o próprio organizador entre os convidados.');
                }
                if (isset($out[$email])) {
                    if ($out[$email]['type'] !== $type) {
                        throw new MicrosoftAgendaException('O mesmo convidado não pode ser obrigatório e opcional.');
                    }

                    continue;
                }
                $out[$email] = ['emailAddress' => ['address' => $email], 'type' => $type];
            }
        }
        if (count($out) > 50) {
            throw new MicrosoftAgendaException('Selecione no máximo 50 convidados por reunião.');
        }

        return array_values($out);
    }

    public static function joinUrl(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! in_array(strtolower($parts['host'] ?? ''), ['teams.microsoft.com', 'teams.live.com', 'teams.cloud.microsoft'], true) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }

        return $url;
    }

    public static function nextPage(mixed $link): string
    {
        if (! is_string($link) || strlen($link) > 16000 || preg_match('/[\x00-\x20\x7f]/', $link) === 1) {
            throw new MicrosoftAgendaException('Paginação do calendário inválida.');
        }
        $parts = parse_url($link);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'graph.microsoft.com' || strtolower($parts['path'] ?? '') !== '/v1.0/me/calendarview' || ! isset($parts['query']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new MicrosoftAgendaException('Paginação do calendário inválida.');
        }

        return 'https://graph.microsoft.com/v1.0/me/calendarView?'.$parts['query'];
    }

    private static function localGraphDate(mixed $value): string
    {
        if (! is_array($value) || ($value['timeZone'] ?? '') !== 'UTC' || ! is_string($value['dateTime'] ?? null)) {
            throw new MicrosoftAgendaException('A Microsoft retornou um horário sem fuso UTC confirmado.');
        }
        $date = $value['dateTime'];
        if (preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,7})?\z/D', $date, $match) !== 1) {
            throw new MicrosoftAgendaException('Horário recebido da Microsoft inválido.');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $match[1], new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d\TH:i:s') !== $match[1]) {
            throw new MicrosoftAgendaException('Horário recebido da Microsoft inválido.');
        }

        return $parsed->setTimezone(new DateTimeZone(self::ZONE))->format('Y-m-d\TH:i');
    }

    /**
     * @param  array<string,mixed>  $event
     * @return array{id:string,subject:string,start:string,end:string,change_key:string,editable:bool,organizer:string,online:bool,join_url:?string,location:string,all_day:bool,cancelled:bool,kind:string,body_preview:string,response:string,attendees:list<array{address:string,name:string,type:string,response:string}>,has_resources:bool}
     */
    public static function event(array $event, string $owner): array
    {
        $organizer = $event['organizer'] ?? [];
        $organizer = is_array($organizer) ? ($organizer['emailAddress'] ?? []) : [];
        $address = is_array($organizer) ? self::text($organizer['address'] ?? null, 254) : '';
        $kind = self::text($event['type'] ?? null, 30);
        $key = self::text($event['changeKey'] ?? null, 1024);
        $allDay = ($event['isAllDay'] ?? null) === true;
        $cancelled = ($event['isCancelled'] ?? null) === true;
        $online = $event['onlineMeeting'] ?? null;
        $location = $event['location'] ?? null;
        $response = $event['responseStatus'] ?? null;
        $attendees = [];
        $resources = false;
        $rawAttendees = $event['attendees'] ?? null;
        if (! is_array($rawAttendees) || ! array_is_list($rawAttendees)) {
            throw new MicrosoftAgendaException('Lista de convidados não confirmada pela Microsoft.');
        }
        foreach ($rawAttendees as $person) {
            if (! is_array($person) || ! is_array($person['emailAddress'] ?? null)) {
                throw new MicrosoftAgendaException('Dados de participante incompletos.');
            }
            $email = self::text($person['emailAddress']['address'] ?? null, 254);
            $type = self::text($person['type'] ?? null, 30);
            $status = $person['status'] ?? null;
            if ($email === '' || ! in_array($type, ['required', 'optional'], true) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $resources = true;
            }
            $attendees[] = ['address' => $email, 'name' => self::text($person['emailAddress']['name'] ?? null), 'type' => $type, 'response' => is_array($status) ? self::text($status['response'] ?? null, 40) : ''];
        }

        $start = self::localGraphDate($event['start'] ?? null);
        $end = self::localGraphDate($event['end'] ?? null);
        $duration = self::localDate($end, 'Y-m-d\TH:i')->getTimestamp() - self::localDate($start, 'Y-m-d\TH:i')->getTimestamp();

        return [
            'id' => self::eventId($event['id'] ?? null),
            'subject' => self::text($event['subject'] ?? null, 250),
            'start' => $start,
            'end' => $end,
            'change_key' => $key,
            'editable' => ($event['isOrganizer'] ?? null) === true && $address !== '' && strcasecmp($address, $owner) === 0 && ($event['isCancelled'] ?? null) === false && ($event['isAllDay'] ?? null) === false && $kind === 'singleInstance' && preg_match('/\A[A-Za-z0-9+\/=_-]{1,1024}\z/D', $key) === 1 && ! $resources && count($attendees) <= 50 && $duration > 0 && $duration <= 86400,
            'organizer' => $address,
            'online' => ($event['isOnlineMeeting'] ?? null) === true,
            'join_url' => is_array($online) ? self::joinUrl($online['joinUrl'] ?? null) : null,
            'location' => is_array($location) ? self::text($location['displayName'] ?? null, 200) : '',
            'all_day' => $allDay,
            'cancelled' => $cancelled,
            'kind' => $kind,
            'body_preview' => self::text($event['bodyPreview'] ?? null, 500),
            'response' => is_array($response) ? self::text($response['response'] ?? null, 40) : '',
            'attendees' => $attendees,
            'has_resources' => $resources,
        ];
    }

    public static function responseLabel(string $value): string
    {
        return match ($value) {
            'accepted' => 'Aceitou', 'tentativelyAccepted' => 'Provisório', 'declined' => 'Recusou', 'organizer' => 'Organizador', default => 'Sem resposta',
        };
    }
}
