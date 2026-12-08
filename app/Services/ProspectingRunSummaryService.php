<?php

namespace App\Services;

use App\Models\ImportBatch;
use Illuminate\Support\Facades\DB;

final class ProspectingRunSummaryService
{
    /**
     * @return list<array{
     *     id: int,
     *     uuid: string,
     *     status: string,
     *     created_at: string|null,
     *     total_rows: int,
     *     processed_rows: int,
     *     discovered_count: int,
     *     known_count: int,
     *     new_candidates_count: int,
     *     lead_count: int,
     *     crm_blocked_count: int,
     *     researched_count: int,
     *     export_identified_count: int,
     *     failed_count: int,
     *     filters: array<string, mixed>
     * }>
     */
    public function recent(
        int $limit = 10
    ): array {
        $limit =
            max(
                1,
                min(
                    50,
                    $limit
                )
            );

        $batches =
            ImportBatch::query()
                ->where(
                    'source_type',
                    'prospecting'
                )
                ->latest('id')
                ->limit(
                    $limit
                )
                ->get();

        if ($batches->isEmpty()) {
            return [];
        }

        // The joined company tables have one row per company (unique company_id).
        // Count import rows, not distinct companies, preserving the existing UI.
        $counts = DB::table('import_items as items')
            ->leftJoin('companies as companies', 'companies.id', '=', 'items.company_id')
            ->leftJoin('company_crm_checks as crm', 'crm.company_id', '=', 'companies.id')
            ->leftJoin('company_sdr_scores as scores', 'scores.company_id', '=', 'companies.id')
            ->leftJoin('company_export_intelligences as research', 'research.company_id', '=', 'companies.id')
            ->whereIn('items.import_batch_id', $batches->modelKeys())
            ->groupBy('items.import_batch_id')
            ->select('items.import_batch_id')
            ->selectRaw('COUNT(CASE WHEN items.status = ? THEN 1 END) AS failed_count', ['failed'])
            ->selectRaw('COUNT(CASE WHEN scores.is_eligible THEN 1 END) AS lead_count')
            ->selectRaw('COUNT(CASE WHEN crm.status IN (?, ?) THEN 1 END) AS crm_blocked_count', ['client', 'opportunity'])
            ->selectRaw('COUNT(CASE WHEN research.research_status = ? THEN 1 END) AS researched_count', ['completed'])
            ->selectRaw('COUNT(CASE WHEN research.direct_status = ? OR research.indirect_status = ? OR research.trading_status = ? THEN 1 END) AS export_identified_count', ['yes', 'yes', 'yes'])
            ->get()
            ->keyBy('import_batch_id');

        $result = [];

        foreach ($batches as $batch) {
            $totals = $counts->get($batch->id);

            $rawMetadata =
                $batch->getAttribute(
                    'metadata'
                );

            /** @var mixed $rawMetadata */
            $metadata =
                is_array(
                    $rawMetadata
                )
                    ? $rawMetadata
                    : [];

            $prospecting =
                data_get(
                    $metadata,
                    'prospecting',
                    []
                );

            if (! is_array($prospecting)) {
                $prospecting = [];
            }

            $knownCount =
                data_get(
                    $prospecting,
                    'known_roots_count'
                );

            /*
             * Compatibilidade com os primeiros
             * lotes criados pelo comando antigo.
             */
            if (! is_numeric($knownCount)) {
                $knownCount =
                    data_get(
                        $prospecting,
                        'existing_roots_count',
                        0
                    );
            }

            $filters =
                data_get(
                    $prospecting,
                    'filters',
                    []
                );

            $result[] = [
                'id' => $batch->id,

                'uuid' => (string) $batch->uuid,

                'status' => (string) $batch->status,

                'created_at' => $batch
                    ->created_at
                    ?->toIso8601String(),

                'total_rows' => (int) $batch->total_rows,

                'processed_rows' => (int) $batch->processed_rows,

                'discovered_count' => (int) data_get(
                    $prospecting,
                    'discovered_count',
                    0
                ),

                'known_count' => is_numeric(
                    $knownCount
                )
                        ? (int) $knownCount
                        : 0,

                'new_candidates_count' => (int) data_get(
                    $prospecting,
                    'new_candidates_count',
                    $batch->total_rows
                ),

                'lead_count' => (int) ($totals->lead_count ?? 0),

                'crm_blocked_count' => (int) ($totals->crm_blocked_count ?? 0),

                'researched_count' => (int) ($totals->researched_count ?? 0),

                'export_identified_count' => (int) ($totals->export_identified_count ?? 0),

                'failed_count' => (int) ($totals->failed_count ?? 0),

                'filters' => is_array($filters)
                        ? $filters
                        : [],
            ];
        }

        return $result;
    }
}
