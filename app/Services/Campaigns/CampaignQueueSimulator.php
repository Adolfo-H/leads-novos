<?php

namespace App\Services\Campaigns;

use App\Models\EmailCampaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Projeção virtual: NUNCA envia e-mail, agenda job, reserva destinatário nem salva no BD.
 *
 * O relógio inicia no minuto atual, com fila virtual vazia e sem concorrência.
 * Reproduz os limites do CampaignDispatcher (janelas móveis de 60 min e
 * 24 horas, e máximo por execução a cada minuto). Não zera à meia-noite.
 */
final class CampaignQueueSimulator
{
    /**
     * @return array{
     *   requested:int,
     *   safe_mode:bool,
     *   hourly_limit:int,
     *   daily_limit:int,
     *   per_tick_limit:int,
     *   first_hour:int,
     *   first_calendar_day:int,
     *   first_24_hours:int,
     *   within_seven_days:int,
     *   remaining:int,
     *   completed:bool,
     *   completion_minutes:int|null,
     *   forecast_starts_at:string,
     *   actual:array{pending:int,reserved:int,sending:int,sent:int,uncertain:int,suppressed:int,replied:int,canceled:int,attempted:int,replies:int,bounces:int,global_suppressions:int,stale_reserved:int,stale_sending:int,drafts:int,running:int,paused:int}
     * }
     */
    public function report(int $requested = 50): array
    {
        // O simulador replica as cotas moveis do dispatcher, sem janela horaria.
        $policyService = app(CampaignSendPolicy::class);
        $policy = $policyService->effective();
        // CAMPANHAS_V70_LIMITES_DINAMICOS: a simulação replica o despachante.
        $hour = max(1, min((int) config('campaign_mail.smtp_approved_per_hour', 100), $policy['hour']));
        $day = max(1, min((int) config('campaign_mail.smtp_approved_per_day', 500), $policy['day']));
        $tick = max(1, min((int) config('campaign_mail.smtp_approved_per_tick', 5), $policy['tick']));
        // Limite de memória exclusivo da prévia; não é um limite de envio real.
        $requested = max(1, min(100000, $requested));

        $start = CarbonImmutable::now((string) config('app.timezone', 'UTC'))->startOfMinute();
        $firstDay = $start->toDateString();
        // Minutos virtuais de cada reserva: permitem duas janelas móveis simultâneas.
        $window = [];
        $hourHead = 0;
        $dayHead = 0;
        $remaining = $requested;
        $firstHour = 0;
        $firstCalendarDay = 0;
        $first24 = 0;
        $completionMinutes = null;

        // Máximo 7 dias: nunca cria jobs nem acessa o SMTP.
        for ($minute = 0; $minute < 10080 && $remaining > 0; $minute++) {
            $instant = $start->addMinutes($minute);
            $calendarDay = $instant->toDateString();
            // >= cutoff no despachante inclui a reserva exatamente no limite.
            while ($hourHead < count($window) && $window[$hourHead] < $minute - 60) {
                $hourHead++;
            }
            while ($dayHead < count($window) && $window[$dayHead] < $minute - 1440) {
                $dayHead++;
            }
            $recentHour = count($window) - $hourHead;
            $recentDay = count($window) - $dayHead;
            $canReserve = max(0, min($remaining, $tick, $hour - $recentHour, $day - $recentDay));
            if ($canReserve === 0) {
                continue;
            }
            for ($i = 0; $i < $canReserve; $i++) {
                $window[] = $minute;
            }
            // Janela diária de 24 horas já considerada em $recentDay.
            $remaining -= $canReserve;
            if ($minute < 60) {
                $firstHour += $canReserve;
            }
            if ($calendarDay === $firstDay) {
                $firstCalendarDay += $canReserve;
            }
            if ($minute < 1440) {
                $first24 += $canReserve;
            }
            if ($remaining === 0) {
                $completionMinutes = $minute;
            }
        }

        $metrics = app(CampaignQueueMetrics::class)->snapshot();
        $campaignStatuses = EmailCampaign::query()->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status')->all();

        return [
            'requested' => $requested,
            'safe_mode' => ! (config('campaign_mail.enabled', false) && config('campaign_mail.live_enabled', false)),
            'hourly_limit' => $hour,
            'daily_limit' => $day,
            'per_tick_limit' => $tick,
            'first_hour' => $firstHour,
            'first_calendar_day' => $firstCalendarDay,
            'first_24_hours' => $first24,
            'within_seven_days' => $requested - $remaining,
            'remaining' => $remaining,
            'completed' => $remaining === 0,
            'completion_minutes' => $completionMinutes,
            'forecast_starts_at' => $start->format('d/m/Y H:i'),
            'actual' => [
                'pending' => $metrics['pending'],
                'reserved' => $metrics['reserved'],
                'sending' => $metrics['sending'],
                'sent' => $metrics['sent'],
                'uncertain' => $metrics['uncertain'],
                'suppressed' => $metrics['suppressed'],
                'replied' => $metrics['replied'],
                'canceled' => $metrics['canceled'],
                'attempted' => $metrics['attempted'],
                'replies' => DB::table('email_campaign_replies')->count(),
                'bounces' => DB::table('email_campaign_bounces')->count(),
                'global_suppressions' => DB::table('email_campaign_suppressions')->count(),
                'stale_reserved' => $metrics['stale_reserved'],
                'stale_sending' => $metrics['stale_sending'],
                'drafts' => (int) ($campaignStatuses['draft'] ?? 0),
                'running' => (int) ($campaignStatuses['running'] ?? 0),
                'paused' => (int) ($campaignStatuses['paused'] ?? 0),
            ],
        ];
    }
}
