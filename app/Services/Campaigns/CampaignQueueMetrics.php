<?php

namespace App\Services\Campaigns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Leitura consistente das contagens da fila; nunca reserva ou reenvia. */
final class CampaignQueueMetrics
{
    /** @return array{pending:int,reserved:int,sending:int,sent:int,uncertain:int,suppressed:int,replied:int,canceled:int,attempted:int,stale_reserved:int,stale_sending:int,reservation_timeout_minutes:int,sending_timeout_minutes:int} */
    public function snapshot(): array
    {
        $reserveMinutes = max(10, min(1440, (int) config('campaign_mail.reserved_stale_minutes', 30)));
        $sendingMinutes = max(10, min(1440, (int) config('campaign_mail.sending_stale_minutes', 30)));
        $now = CarbonImmutable::now('UTC');
        $reservedBefore = $now->subMinutes($reserveMinutes)->format('Y-m-d H:i:s');
        $sendingBefore = $now->subMinutes($sendingMinutes)->format('Y-m-d H:i:s');

        $counts = DB::table('email_campaign_recipients')
            ->selectRaw("COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending")
            ->selectRaw("COUNT(CASE WHEN status = 'reserved' THEN 1 END) AS reserved")
            ->selectRaw("COUNT(CASE WHEN status = 'sending' THEN 1 END) AS sending")
            ->selectRaw("COUNT(CASE WHEN status = 'sent' THEN 1 END) AS sent")
            ->selectRaw("COUNT(CASE WHEN status = 'uncertain' THEN 1 END) AS uncertain")
            ->selectRaw("COUNT(CASE WHEN status = 'suppressed' THEN 1 END) AS suppressed")
            ->selectRaw("COUNT(CASE WHEN status = 'replied' THEN 1 END) AS replied")
            ->selectRaw("COUNT(CASE WHEN status = 'canceled' THEN 1 END) AS canceled")
            ->selectRaw('COUNT(attempted_at) AS attempted')
            ->selectRaw("COUNT(CASE WHEN status = 'reserved' AND (reserved_at IS NULL OR reserved_at < ?) THEN 1 END) AS stale_reserved", [$reservedBefore])
            ->selectRaw("COUNT(CASE WHEN status = 'sending' AND (attempted_at IS NULL OR attempted_at < ?) THEN 1 END) AS stale_sending", [$sendingBefore])
            ->first();

        return [
            'pending' => (int) ($counts->pending ?? 0),
            'reserved' => (int) ($counts->reserved ?? 0),
            'sending' => (int) ($counts->sending ?? 0),
            'sent' => (int) ($counts->sent ?? 0),
            'uncertain' => (int) ($counts->uncertain ?? 0),
            'suppressed' => (int) ($counts->suppressed ?? 0),
            'replied' => (int) ($counts->replied ?? 0),
            'canceled' => (int) ($counts->canceled ?? 0),
            'attempted' => (int) ($counts->attempted ?? 0),
            'stale_reserved' => (int) ($counts->stale_reserved ?? 0),
            'stale_sending' => (int) ($counts->stale_sending ?? 0),
            'reservation_timeout_minutes' => $reserveMinutes,
            'sending_timeout_minutes' => $sendingMinutes,
        ];
    }
}
