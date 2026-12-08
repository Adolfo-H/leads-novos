<?php

namespace App\Services\Campaigns;

/**
 * Monitor somente de leitura da fila comercial.
 *
 * Nunca chama Mail, Queue ou altera o banco. O objetivo e localizar
 * mensagens reservadas ou iniciadas que nao avancaram de estado.
 */
final class CampaignQueueHealth
{
    /**
     * @return array{
     *   safe_mode: bool,
     *   queue: string,
     *   reservation_timeout_minutes: int,
     *   sending_timeout_minutes: int,
     *   pending: int,
     *   reserved: int,
     *   sending: int,
     *   sent: int,
     *   uncertain: int,
     *   suppressed: int,
     *   canceled: int,
     *   stale_reserved: int,
     *   stale_sending: int
     * }
     */
    public function snapshot(): array
    {
        $metrics = app(CampaignQueueMetrics::class)->snapshot();

        return [
            'safe_mode' => ! (config('campaign_mail.enabled', false) && config('campaign_mail.live_enabled', false)),
            'queue' => (string) config('campaign_mail.queue', 'campaigns'),
            'reservation_timeout_minutes' => $metrics['reservation_timeout_minutes'],
            'sending_timeout_minutes' => $metrics['sending_timeout_minutes'],
            'pending' => $metrics['pending'],
            'reserved' => $metrics['reserved'],
            'sending' => $metrics['sending'],
            'sent' => $metrics['sent'],
            'uncertain' => $metrics['uncertain'],
            'suppressed' => $metrics['suppressed'],
            'canceled' => $metrics['canceled'],
            'stale_reserved' => $metrics['stale_reserved'],
            'stale_sending' => $metrics['stale_sending'],
        ];
    }
}
