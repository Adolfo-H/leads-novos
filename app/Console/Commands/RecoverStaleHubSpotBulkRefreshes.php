<?php

namespace App\Console\Commands;

use App\Jobs\RefreshCompanyFromHubSpot;
use App\Models\HubSpotRefreshItem;
use App\Services\HubSpotRefreshRunService;
use Illuminate\Console\Command;

final class RecoverStaleHubSpotBulkRefreshes extends Command
{
    protected $signature =
        'hubspot:bulk-recover
        {--minutes=20 : Tempo mínimo para considerar o item abandonado}
        {--limit=100 : Máximo de itens por execução}';

    protected $description =
        'Reenfileira itens abandonados de conferências gerais do HubSpot';

    public function handle(HubSpotRefreshRunService $runs): int
    {
        $minutes =
            max(
                20,
                (int) $this->option(
                    'minutes'
                )
            );

        $limit =
            min(
                500,
                max(
                    1,
                    (int) $this->option(
                        'limit'
                    )
                )
            );

        /*
         * RefreshCompanyFromHubSpot possui timeout
         * de 240 segundos e uniqueFor de 15 minutos.
         *
         * O padrão de 20 minutos garante que não
         * tentaremos recuperar um job saudável que
         * ainda esteja dentro da janela normal.
         */
        $cutoff = now()->subMinutes($minutes);

        $items =
            HubSpotRefreshItem::query()
                ->whereIn(
                    'status',
                    [
                        'queued',
                        'running',
                    ]
                )
                ->where(
                    'updated_at',
                    '<=',
                    $cutoff
                )
                ->whereHas(
                    'run',
                    function ($query): void {
                        $query->whereIn(
                            'status',
                            [
                                'queued',
                                'running',
                            ]
                        );
                    }
                )
                ->orderBy(
                    'updated_at'
                )
                ->orderBy(
                    'id'
                )
                ->limit(
                    $limit
                )
                ->get();

        $queued = 0;

        foreach ($items as $item) {
            if (! $runs->reserveStaleItem($item->id, $cutoff)) {
                continue;
            }

            // Persistimos a reserva antes da fila. Uma falha do Redis deixa
            // o item recuperável novamente após a janela, sem reabrir concluídos.
            RefreshCompanyFromHubSpot::dispatch(
                $item->company_id,
                $item->id,
            );

            $queued++;
        }

        $this->info(
            'Itens stale selecionados: '
            .$items->count()
            .' | reenfileirados: '
            .$queued
        );

        return self::SUCCESS;
    }
}
