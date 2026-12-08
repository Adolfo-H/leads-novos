<?php

namespace App\Services\Agenda;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Read-only published calendar subscriptions; never creates or edits external events. */
final class TeamAgendaV3035
{
    public const ZONE = 'America/Sao_Paulo';

    public const SHARING = ['off' => 'Não sincronizar', 'personal' => 'Somente eu', 'busy' => 'Equipe: somente horários ocupados', 'details' => 'Equipe: títulos e horários'];

    /** @return array{start:CarbonImmutable,end:CarbonImmutable} */
    public static function window(): array
    {
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();

        return ['start' => $today->subDays(30)->utc(), 'end' => $today->addDays(91)->utc()];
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
            if ($account->provider !== 'ics') {
                throw new RuntimeException('Conexão antiga desativada. Cadastre o calendário por ICS.');
            }

            return app(PublishedCalendarV3036::class)->sync($account);
        } catch (Throwable $exception) {
            // The controller/command sanitizes failures; never report URLs or provider bodies.
            DB::table('ec_agenda_calendars')->where('account_id', $accountId)->where('sharing', '!=', 'off')->whereIn('account_id', DB::table('ec_agenda_accounts')->where('user_id', $ownerId)->select('id'))->update(['sync_failed' => true]);
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /** @return list<array{title:string,owner:string,start:string,end:string,all_day:bool,stale:bool,join_url:?string,link_state:string}> */
    public function visible(int $viewer, CarbonImmutable $start, CarbonImmutable $end, ?int $person = null, ?bool $meetingLinksReady = null): array
    {
        $query = DB::table('ec_agenda_events as e')->join('ec_agenda_calendars as c', 'c.id', '=', 'e.calendar_id')->join('ec_agenda_accounts as a', 'a.id', '=', 'c.account_id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('u.commercial_role', 'manager')->whereNotNull('u.email_verified_at')->where('a.provider', 'ics')->where('c.sharing', '!=', 'off')
            ->where('e.starts_at', '<', $end->utc()->format('Y-m-d H:i:s'))->where('e.ends_at', '>', $start->utc()->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($viewer): void {
                $q->where('a.user_id', $viewer)->orWhere(function ($shared): void {
                    $shared->whereIn('c.sharing', ['busy', 'details'])->where('e.busy', true);
                });
            });
        if ($person !== null) {
            $query->where('a.user_id', $person);
        }
        $columns = ['e.title', 'e.starts_at', 'e.ends_at', 'e.all_day', 'e.private', 'a.user_id', 'u.name', 'c.sharing', 'c.sync_failed', 'c.synced_at'];
        if ($meetingLinksReady ?? MeetingLinkV3037::schemaReady()) {
            $columns[] = 'e.join_url_encrypted';
            $columns[] = 'c.share_meeting_links';
        }
        $rows = $query->orderBy('e.starts_at')->orderBy('e.id')->limit(10001)->get($columns);
        if ($rows->count() > 10000) {
            throw new RuntimeException('Muitos eventos. Filtre por responsável.');
        }
        $result = [];
        foreach ($rows as $row) {
            $owner = (int) $row->user_id === $viewer;
            $title = $row->private ? 'Compromisso privado' : (($owner || $row->sharing === 'details') ? MeetingLinkV3037::redactTitle((string) $row->title) : 'Ocupado');
            $stale = (bool) $row->sync_failed || $row->synced_at === null || CarbonImmutable::parse((string) $row->synced_at, 'UTC')->lt(CarbonImmutable::now('UTC')->subHours(2));
            $allowed = ! $row->private && ($owner || ($row->sharing === 'details' && (bool) ($row->share_meeting_links ?? false)));
            $join = null;
            $state = 'hidden';
            if ($allowed) {
                $state = $stale ? 'stale' : 'unavailable';
                if (! $stale && is_string($row->join_url_encrypted ?? null)) {
                    try {
                        $candidate = Crypt::decryptString($row->join_url_encrypted);
                        if (MeetingLinkV3037::accepts($candidate)) {
                            $join = $candidate;
                            $state = 'available';
                        }
                    } catch (Throwable) {
                        // A corrupt credential never breaks the calendar or exposes the URL.
                    }
                }
            }
            $result[] = ['title' => $title, 'owner' => (string) $row->name, 'start' => (string) $row->starts_at, 'end' => (string) $row->ends_at, 'all_day' => (bool) $row->all_day, 'stale' => $stale, 'join_url' => $join, 'link_state' => $state];
        }

        return $result;
    }
}
