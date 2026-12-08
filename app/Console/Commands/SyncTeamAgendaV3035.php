<?php

namespace App\Console\Commands;

use App\Services\Agenda\TeamAgendaV3035;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class SyncTeamAgendaV3035 extends Command
{
    protected $signature = 'agenda:sincronizar';

    protected $description = 'Atualiza somente agendas autorizadas e selecionadas pelos usuários internos.';

    public function handle(TeamAgendaV3035 $agenda): int
    {
        if (! config('agenda_v3035.auto_sync')) {
            $this->info('Sincronização programada desabilitada. Use a Agenda para atualizar manualmente.');

            return self::SUCCESS;
        }
        $failures = 0;
        $accounts = DB::table('ec_agenda_accounts as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('u.commercial_role', 'manager')->whereNotNull('u.email_verified_at')->where('a.provider', 'ics')
            ->whereExists(function ($q): void {
                $q->selectRaw('1')->from('ec_agenda_calendars as c')->whereColumn('c.account_id', 'a.id')->where('c.sharing', '!=', 'off');
            })->orderBy('a.id')->get(['a.id', 'a.user_id']);
        foreach ($accounts as $account) {
            try {
                $failures += $agenda->sync((int) $account->id, (int) $account->user_id);
            } catch (Throwable) {
                $failures++;
                $this->warn('Agenda pendente para conta local #'.(int) $account->id.'.');
            }
        }
        $this->info('Contas verificadas: '.$accounts->count().'; falhas: '.$failures.'.');

        return $failures ? self::FAILURE : self::SUCCESS;
    }
}
