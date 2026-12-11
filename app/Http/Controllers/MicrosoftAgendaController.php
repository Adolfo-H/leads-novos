<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Agenda\MicrosoftAgendaAccounts;
use App\Services\Agenda\MicrosoftAgendaException;
use App\Services\Agenda\MicrosoftGraphCalendar;
use App\Services\Agenda\MicrosoftMeetingData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Throwable;

final class MicrosoftAgendaController extends Controller
{
    public function __construct(private readonly MicrosoftAgendaAccounts $accounts, private readonly MicrosoftGraphCalendar $graph) {}

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager() && $actor->hasVerifiedEmail(), 403);

        return $actor;
    }

    private function redirect(string $message, bool $success = false, ?string $id = null): RedirectResponse
    {
        return redirect()->route('agenda.microsoft.index', $id === null ? [] : ['event' => $id])->with($success ? 'ms_ok' : 'ms_error', $message)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function error(Throwable $e): RedirectResponse
    {
        // Do not flash remote payloads, raw exceptions, authorization codes or tokens.
        return $this->redirect($e instanceof MicrosoftAgendaException ? $e->getMessage() : 'Operação não concluída. Confira a agenda e a conexão antes de tentar novamente.');
    }

    public function connect(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            if (! $this->accounts->schemaReady()) {
                throw new MicrosoftAgendaException('A migration da agenda Microsoft ainda não foi aplicada.');
            }
            $config = $this->graph->configuration();
            $this->graph->authorizedEmail($actor->email);
            $state = bin2hex(random_bytes(32));
            $verifier = bin2hex(random_bytes(32));
            $request->session()->put('agenda_microsoft_oauth', ['user' => $actor->id, 'state' => $state, 'verifier' => $verifier, 'expires' => time() + 600, 'configuration' => $config['key']]);

            return redirect()->away($this->graph->authorizationUrl($state, $verifier, $actor->email))->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    public function callback(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $session = $request->session()->pull('agenda_microsoft_oauth');
        $state = $request->query('state');
        $code = $request->query('code');
        if (! is_array($session) || ($session['user'] ?? null) !== $actor->id || ! is_string($session['state'] ?? null) || ! is_string($state) || ! hash_equals($session['state'], $state) || ! is_int($session['expires'] ?? null) || $session['expires'] < time() || ! is_string($session['verifier'] ?? null) || ! is_string($session['configuration'] ?? null) || $request->query('error') !== null || ! is_string($code) || trim($code) === '' || strlen($code) > 16000) {
            return $this->redirect('Conexão não autorizada, recusada ou expirada. Inicie novamente pelo Prospector.');
        }
        try {
            $this->accounts->connect($actor, $code, $session['verifier'], $session['configuration']);

            return $this->redirect('Conta Microsoft conectada. Você já pode consultar suas reuniões.', true);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $today = new \DateTimeImmutable('today', new \DateTimeZone(MicrosoftMeetingData::ZONE));
        $start = $today;
        $end = $today->modify('+6 days');
        $events = [];
        $selected = null;
        $error = null;
        $teams = false;
        $ready = $this->accounts->schemaReady();
        $configured = $this->graph->configured();
        $authorizedEmail = $this->graph->allowedEmail($actor->email);
        $connected = $ready && $configured && $this->accounts->connected($actor);
        $connection = $ready ? $this->accounts->connection($actor) : null;
        $unresolved = $this->accounts->unresolved($actor);
        if ($connected) {
            try {
                $from = $request->query('from');
                $until = $request->query('until');
                if ($from !== null || $until !== null) {
                    if (! is_string($from) || ! is_string($until)) {
                        throw new MicrosoftAgendaException('Informe o período inicial e final.');
                    }
                    $start = MicrosoftMeetingData::localDate($from, 'Y-m-d');
                    $end = MicrosoftMeetingData::localDate($until, 'Y-m-d');
                }
                if ($end < $start || $end > $start->modify('+30 days')) {
                    throw new MicrosoftAgendaException('Escolha um período de até 31 dias.');
                }
                $access = $this->accounts->access($actor);
                $teams = $this->graph->supportsTeams($access['token']);
                foreach ($this->graph->list($access['token'], $start->format(DATE_ATOM), $end->modify('+1 day')->format(DATE_ATOM)) as $event) {
                    $events[] = MicrosoftMeetingData::event($event, $access['email']);
                }
                usort($events, static fn (array $a, array $b): int => strcmp($a['start'], $b['start']));
                $id = $request->query('event');
                if ($id !== null) {
                    $selected = MicrosoftMeetingData::event($this->graph->event($access['token'], MicrosoftMeetingData::eventId($id)), $access['email']);
                }
            } catch (Throwable $e) {
                $events = [];
                $selected = null;
                $error = $e instanceof MicrosoftAgendaException ? $e->getMessage() : 'Não foi possível consultar o calendário Microsoft. Atualize ou reconecte sua conta.';
            }
        }
        $canWrite = $connected && $error === null && $unresolved === [];
        $nextHour = (new \DateTimeImmutable('now', new \DateTimeZone(MicrosoftMeetingData::ZONE)))->modify('+1 hour');
        $nextHour = $nextHour->setTime((int) $nextHour->format('H'), 0);

        return response()->view('agenda.microsoft.index', [
            'ready' => $ready, 'configured' => $configured, 'connected' => $connected, 'authorizedEmail' => $authorizedEmail,
            'linkedEmail' => $connection?->mailbox_email, 'hasConnection' => $connection?->token_cipher !== null,
            'error' => $error, 'events' => $events, 'selected' => $selected, 'teams' => $teams,
            'canWrite' => $canWrite, 'unresolved' => $unresolved, 'from' => $start->format('Y-m-d'), 'until' => $end->format('Y-m-d'),
            'defaultStart' => $nextHour->format('Y-m-d\TH:i'), 'defaultEnd' => $nextHour->modify('+1 hour')->format('Y-m-d\TH:i'),
            'createOperation' => (string) Str::uuid(), 'updateOperation' => (string) Str::uuid(), 'cancelOperation' => (string) Str::uuid(),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function input(Request $request, string $field, int $limit, bool $required = false): string
    {
        $value = $request->input($field, '');
        if ($value === null && ! $required) {
            return '';
        }
        if (! is_string($value) || mb_strlen($value) > $limit || ($required && trim($value) === '')) {
            throw new MicrosoftAgendaException('Confira os campos obrigatórios e o tamanho dos textos.');
        }

        return trim($value);
    }

    private function operation(Request $request): string
    {
        $id = $this->input($request, 'operation', 36, true);
        if (! Str::isUuid($id) || $request->input('confirm') !== '1') {
            throw new MicrosoftAgendaException('Confirme a operação na agenda antes de continuar.');
        }

        return $id;
    }

    /** @return array<string,mixed> */
    private function meetingPayload(Request $request, string $email): array
    {
        return MicrosoftMeetingData::times($this->input($request, 'start', 16, true), $this->input($request, 'end', 16, true)) + [
            'subject' => $this->input($request, 'subject', 250, true),
            'location' => ['displayName' => $this->input($request, 'location', 200)],
            'attendees' => MicrosoftMeetingData::attendees($this->input($request, 'required_attendees', 13000), $this->input($request, 'optional_attendees', 13000), $email),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            $operation = $this->operation($request);
            $access = $this->accounts->access($actor);
            $payload = $this->meetingPayload($request, $access['email']);
            $online = $request->input('teams') === '1';
            if ($online && ! $this->graph->supportsTeams($access['token'])) {
                throw new MicrosoftAgendaException('O calendário Microsoft não confirmou suporte à criação automática de links Teams. Confira os recursos da conta. Nenhum convite foi enviado.');
            }
            $payload['body'] = ['contentType' => 'text', 'content' => $this->input($request, 'notes', 4000)];
            $payload['isOnlineMeeting'] = $online;
            if ($online) {
                $payload['onlineMeetingProvider'] = 'teamsForBusiness';
            }
            $payload['responseRequested'] = true;
            $this->accounts->reserve($actor, $access, $operation, 'create', null);
            try {
                $id = $this->graph->create($access['token'], $payload, $operation);
                $this->accounts->finish($actor, $operation, true, $id);
            } catch (Throwable) {
                $this->markUncertain($actor, $operation);

                return $this->redirect('Não foi possível confirmar a criação. Confira o calendário antes de tentar novamente; novas gravações foram bloqueadas.');
            }

            return $this->redirect('Evento criado no calendário Microsoft. Os convites são processados pelo Outlook. Confira o link e as respostas nos detalhes.', true, $id);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    private function markUncertain(User $actor, string $operation): void
    {
        try {
            $this->accounts->finish($actor, $operation, false);
        } catch (Throwable) {
            // If storage fails, the pending row still blocks the next operation.
        }
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            $operation = $this->operation($request);
            $access = $this->accounts->access($actor);
            $id = MicrosoftMeetingData::eventId($request->input('event_id'));
            $current = MicrosoftMeetingData::event($this->graph->event($access['token'], $id), $access['email']);
            if (! $current['editable'] || ! hash_equals($current['change_key'], $this->input($request, 'change_key', 1024, true))) {
                throw new MicrosoftAgendaException('Reunião não editável ou alterada desde a abertura. Atualize a página.');
            }
            if (! $request->has(['required_attendees', 'optional_attendees', 'location'])) {
                throw new MicrosoftAgendaException('Formulário incompleto. Atualize a reunião antes de continuar.');
            }
            $payload = $this->meetingPayload($request, $access['email']);
            // Only change fields selected by the organizer. Never replace an existing
            // meeting body: Outlook may store the Teams join information in its HTML.
            if ($payload['subject'] === $current['subject']) {
                unset($payload['subject']);
            }
            if ($this->input($request, 'start', 16, true) === $current['start'] && $this->input($request, 'end', 16, true) === $current['end']) {
                unset($payload['start'], $payload['end']);
            }
            if ($this->input($request, 'location', 200) === $current['location']) {
                unset($payload['location']);
            }
            $required = [];
            $optional = [];
            foreach ($current['attendees'] as $attendee) {
                if ($attendee['type'] === 'required') {
                    $required[] = $attendee['address'];
                } else {
                    $optional[] = $attendee['address'];
                }
            }
            $before = MicrosoftMeetingData::attendees(implode(',', $required), implode(',', $optional), $access['email']);
            $after = MicrosoftMeetingData::attendees($this->input($request, 'required_attendees', 13000), $this->input($request, 'optional_attendees', 13000), $access['email']);
            $beforeSet = array_map(static fn (array $a): string => $a['type'].':'.$a['emailAddress']['address'], $before);
            $afterSet = array_map(static fn (array $a): string => $a['type'].':'.$a['emailAddress']['address'], $after);
            sort($beforeSet);
            sort($afterSet);
            if ($beforeSet === $afterSet) {
                unset($payload['attendees']);
            }
            if (! $current['online'] && $request->input('teams') === '1') {
                if (! $this->graph->supportsTeams($access['token'])) {
                    throw new MicrosoftAgendaException('Teams não disponível para este calendário.');
                }
                $payload['isOnlineMeeting'] = true;
                $payload['onlineMeetingProvider'] = 'teamsForBusiness';
            }
            if ($payload === []) {
                return $this->redirect('Nenhuma alteração foi necessária.', true, $id);
            }
            $this->accounts->reserve($actor, $access, $operation, 'update', $id);
            try {
                $this->graph->update($access['token'], $id, $payload, $current['change_key']);
                $this->accounts->finish($actor, $operation, true, $id);
            } catch (Throwable) {
                $this->markUncertain($actor, $operation);

                return $this->redirect('Alteração sem confirmação. Confira o calendário antes de liberar novas operações.');
            }

            return $this->redirect('Reunião atualizada. O Outlook processa os avisos de alteração aos participantes.', true, $id);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    public function cancel(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            $operation = $this->operation($request);
            $access = $this->accounts->access($actor);
            $id = MicrosoftMeetingData::eventId($request->input('event_id'));
            $current = MicrosoftMeetingData::event($this->graph->event($access['token'], $id), $access['email']);
            if (! $current['editable'] || ! hash_equals($current['change_key'], $this->input($request, 'change_key', 1024, true))) {
                throw new MicrosoftAgendaException('Reunião não cancelável ou alterada desde a abertura. Atualize a página.');
            }
            $comment = $this->input($request, 'comment', 1000);
            $this->accounts->reserve($actor, $access, $operation, 'cancel', $id);
            try {
                $this->graph->cancel($access['token'], $id, $comment, $current['attendees'] !== [], $current['change_key']);
                $this->accounts->finish($actor, $operation, true, $id);
            } catch (Throwable) {
                $this->markUncertain($actor, $operation);

                return $this->redirect('Cancelamento sem confirmação. Confira o calendário antes de liberar novas operações.');
            }

            return $this->redirect('A Microsoft aceitou o cancelamento ou a remoção do compromisso. Atualize para conferir o resultado.', true);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            $this->accounts->disconnect($actor);
            $request->session()->forget('agenda_microsoft_oauth');

            return $this->redirect('Credenciais locais removidas. Nenhuma reunião externa foi alterada.', true);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }

    public function reconcile(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            $operation = $this->operation($request);
            $this->accounts->reconcile($actor, $operation);

            return $this->redirect('Conferência registrada. Nenhuma solicitação foi reenviada.', true);
        } catch (Throwable $e) {
            return $this->error($e);
        }
    }
}
