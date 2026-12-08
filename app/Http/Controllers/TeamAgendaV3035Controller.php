<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Agenda\MeetingLinkV3037;
use App\Services\Agenda\PublishedCalendarV3036;
use App\Services\Agenda\TeamAgendaV3035;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

final class TeamAgendaV3035Controller extends Controller
{
    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->isCommercialManager() && $actor->hasVerifiedEmail(), 403);

        return $actor;
    }

    public function index(Request $request, TeamAgendaV3035 $agenda): Response
    {
        $actor = $this->actor($request);
        $today = CarbonImmutable::now(TeamAgendaV3035::ZONE)->startOfDay();
        $weekInput = $request->query('week');
        $week = $today->startOfWeek(CarbonImmutable::MONDAY);
        if (is_string($weekInput) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $weekInput) === 1) {
            try {
                $candidate = CarbonImmutable::parse($weekInput, TeamAgendaV3035::ZONE)->startOfDay();
                if ($candidate->format('Y-m-d') === $weekInput && $candidate >= $today->subDays(37) && $candidate <= $today->addDays(90)) {
                    $week = $candidate->startOfWeek(CarbonImmutable::MONDAY);
                }
            } catch (Throwable) {
                // Invalid navigation date falls back to the current week.
            }
        }
        $end = $week->addDays(7);
        $personInput = $request->query('person');
        $person = is_string($personInput) && ctype_digit($personInput) && (int) $personInput > 0 ? (int) $personInput : null;
        $people = DB::table('users')->where('commercial_role', 'manager')->whereNotNull('email_verified_at')->orderBy('name')->get(['id', 'name']);
        if ($person !== null && ! $people->contains(fn ($user) => (int) $user->id === $person)) {
            $person = null;
        }
        $accounts = DB::table('ec_agenda_accounts')->where('user_id', $actor->id)->orderBy('provider')->orderBy('id')->get(['id', 'provider', 'label']);
        $linksReady = MeetingLinkV3037::schemaReady();
        $calendarColumns = ['id', 'account_id', 'name', 'sharing', 'synced_at', 'sync_failed'];
        if ($linksReady) {
            $calendarColumns[] = 'share_meeting_links';
        }
        $calendars = DB::table('ec_agenda_calendars')->whereIn('account_id', $accounts->pluck('id')->all())->orderBy('name')->get($calendarColumns)->groupBy('account_id');
        $visible = $agenda->visible($actor->id, $week, $end, $person, $linksReady);
        $days = [];
        $dayNames = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
        for ($i = 0; $i < 7; $i++) {
            $day = $week->addDays($i);
            $entries = [];
            foreach ($visible as $event) {
                $start = CarbonImmutable::parse($event['start'], 'UTC')->setTimezone(TeamAgendaV3035::ZONE);
                $finish = CarbonImmutable::parse($event['end'], 'UTC')->setTimezone(TeamAgendaV3035::ZONE);
                if ($start < $day->addDay() && $finish > $day) {
                    $entries[] = $event + ['time' => $event['all_day'] ? 'Dia inteiro' : ($start < $day ? '00:00' : $start->format('H:i')).' – '.($finish >= $day->addDay() ? '24:00' : $finish->format('H:i'))];
                }
            }
            $days[] = ['name' => $dayNames[$i], 'date' => $day->format('d/m'), 'today' => $day->isSameDay($today), 'events' => $entries];
        }
        // Show freshness only for calendars explicitly shared, never private calendar names/accounts.
        $freshAfter = CarbonImmutable::now('UTC')->subHours(2)->format('Y-m-d H:i:s');
        $startUtc = $week->utc()->format('Y-m-d H:i:s');
        $endUtc = $end->utc()->format('Y-m-d H:i:s');
        $coverage = DB::table('ec_agenda_calendars as c')->join('ec_agenda_accounts as a', 'a.id', '=', 'c.account_id')
            ->where('a.provider', 'ics')->whereIn('c.sharing', ['busy', 'details'])->whereIn('a.user_id', $people->pluck('id')->all())
            ->get(['a.user_id', 'a.provider', 'c.synced_at', 'c.sync_failed', 'c.window_start', 'c.window_end'])->groupBy('user_id');
        $peopleStatus = [];
        foreach ($people as $member) {
            $shared = $coverage->get($member->id, collect());
            $fresh = $shared->isNotEmpty() && $shared->every(fn ($c) => ! $c->sync_failed && $c->synced_at !== null && (string) $c->synced_at >= $freshAfter && $c->window_start !== null && (string) $c->window_start <= $startUtc && $c->window_end !== null && (string) $c->window_end >= $endUtc);
            $hasIcs = $shared->contains(fn ($c) => $c->provider === 'ics');
            $recent = $shared->isNotEmpty() && $shared->every(fn ($c) => ! $c->sync_failed && $c->synced_at !== null && (string) $c->synced_at >= $freshAfter);
            $state = $shared->isEmpty() ? 'Sem agenda compartilhada' : ($fresh ? 'Sincronizada para o período' : 'Atualização necessária / período parcial');
            if ($hasIcs && $recent) {
                $state = 'Atualizada · cobertura do link ICS não confirmada';
            }
            $peopleStatus[] = ['name' => $member->name, 'state' => $state];
        }
        $previous = $week->subWeek() >= $today->subDays(37) ? $week->subWeek()->format('Y-m-d') : null;
        $next = $week->addWeek() <= $today->addDays(90) ? $week->addWeek()->format('Y-m-d') : null;

        return response()->view('agenda.index-v3035', ['actor' => $actor, 'people' => $people, 'person' => $person, 'accounts' => $accounts, 'calendars' => $calendars, 'linksReady' => $linksReady, 'days' => $days, 'week' => $week, 'previous' => $previous, 'next' => $next, 'peopleStatus' => $peopleStatus, 'sharing' => TeamAgendaV3035::SHARING])->header('Cache-Control', 'private, no-store');
    }

    public function connectIcs(Request $request, PublishedCalendarV3036 $published): RedirectResponse
    {
        $actor = $this->actor($request);
        // Avoid validator flashing the private link into session old input.
        $name = $request->input('ics_name');
        $url = $request->input('ics_url');
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || str_contains($name, '://') || ! is_string($url) || ! PublishedCalendarV3036::accepts($url) || $request->input('ics_confirm') !== '1') {
            return redirect()->route('agenda.index')->with('agenda_error', 'Confira o nome, o link ICS do Outlook ou Google e a autorização de publicação.');
        }
        try {
            $published->connect($actor->id, trim($name), $url);
        } catch (Throwable) {
            return redirect()->route('agenda.index')->with('agenda_error', 'Não foi possível cadastrar a agenda ICS. Confira o limite de conexões e tente novamente.');
        }

        return redirect()->route('agenda.index')->with('agenda_ok', 'Agenda ICS cadastrada. Escolha a visibilidade e clique em Sincronizar agora.');
    }

    public function sharing(Request $request, int $calendar): RedirectResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['sharing' => ['required', Rule::in(array_keys(TeamAgendaV3035::SHARING))], 'share_meeting_links' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($actor, $calendar, $data): void {
            $row = DB::table('ec_agenda_calendars')->where('id', $calendar)->whereIn('account_id', DB::table('ec_agenda_accounts')->where('user_id', $actor->id)->where('provider', 'ics')->select('id'))->lockForUpdate()->first();
            abort_if($row === null, 404);
            $updates = ['sharing' => $data['sharing'], 'updated_at' => now('UTC')];
            if (MeetingLinkV3037::schemaReady()) {
                $updates['share_meeting_links'] = $data['sharing'] === 'details' && (bool) ($data['share_meeting_links'] ?? false);
            }
            DB::table('ec_agenda_calendars')->where('id', $calendar)->update($updates);
            if ($data['sharing'] === 'off') {
                DB::table('ec_agenda_events')->where('calendar_id', $calendar)->delete();
                DB::table('ec_agenda_calendars')->where('id', $calendar)->update(['synced_at' => null, 'window_start' => null, 'window_end' => null, 'sync_failed' => false]);
            }
        });

        return redirect()->route('agenda.index')->with('agenda_ok', 'Compartilhamento atualizado. Sincronize a conta para atualizar os eventos.');
    }

    public function sync(Request $request, int $account, TeamAgendaV3035 $agenda): RedirectResponse
    {
        $actor = $this->actor($request);
        abort_unless(DB::table('ec_agenda_accounts')->where('id', $account)->where('user_id', $actor->id)->where('provider', 'ics')->exists(), 404);
        try {
            $failures = $agenda->sync($account, $actor->id);
        } catch (Throwable) {
            return redirect()->route('agenda.index')->with('agenda_error', 'Sincronização não concluída. Confira a publicação ICS e reconecte se necessário.');
        }

        return redirect()->route('agenda.index')->with($failures ? 'agenda_error' : 'agenda_ok', $failures ? 'Algumas agendas não atualizaram. Os dados anteriores estão sinalizados como desatualizados.' : 'Agendas selecionadas sincronizadas.');
    }

    public function disconnect(Request $request, int $account): RedirectResponse
    {
        $actor = $this->actor($request);
        $request->validate(['confirm' => ['required', 'accepted']]);
        $deleted = DB::table('ec_agenda_accounts')->where('id', $account)->where('user_id', $actor->id)->delete();
        abort_unless($deleted === 1, 404);

        return redirect()->route('agenda.index')->with('agenda_ok', 'Conta desconectada; credenciais e cópias locais removidas. Os calendários externos não foram alterados.');
    }
}
