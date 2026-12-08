<?php

namespace App\Services;

use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class ProspectingEngineService
{
    public function __construct(
        private readonly ProspectingDiscoveryService $discovery,
        private readonly CnpjImportService $import,
        private readonly ImportQueueService $queue,
    ) {}

    /**
     * @param  list<string>  $states
     * @param  list<string>  $cnaes
     * @param  list<string>|null  $sizeCodes
     * @return array{
     *     items: list<array<string, mixed>>,
     *     discovered_count: int,
     *     known_count: int,
     *     new_count: int,
     *     dataset_version: string|null,
     *     filters: array<string, mixed>
     * }
     */
    public function preview(
        int $limit,
        array $states,
        array $cnaes,
        ?float $minCapital = null,
        ?array $sizeCodes = null,
        int $offset = 0,
    ): array {
        $limit =
            max(
                1,
                min(
                    200,
                    $limit
                )
            );

        $offset =
            max(
                0,
                $offset
            );

        $pageSize =
            max(
                50,
                min(
                    250,
                    $limit * 2
                )
            );

        $maxPages = 20;

        $seenRoots = [];
        $newItems = [];
        $knownCount = 0;
        $lastFilters = [];
        $datasetVersion = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $pageResult = $this->discovery->discover(
                limit: $pageSize,
                offset: $offset + ($page * $pageSize),
                states: $states,
                cnaes: $cnaes,
                minCapital: $minCapital,
                sizeCodes: $sizeCodes,
                datasetVersion: $datasetVersion,
            );

            $datasetVersion = $pageResult['dataset_version'];
            $lastFilters = $pageResult['filters'];

            // A27: uma pagina bruta pode conter somente optantes excluidos.
            $sourceRows = $pageResult['source_row_count'];
            if ($sourceRows === 0) {
                break;
            }

            $pageItems = [];
            $pageRoots = [];
            foreach ($pageResult['items'] as $item) {
                $root = $item['cnpj_root'];
                if (isset($seenRoots[$root])) {
                    continue;
                }

                $seenRoots[$root] = true;
                // Preserve string roots (including leading zeros), not array_keys()
                // which converts some numeric CNPJ roots to integer keys.
                $pageRoots[] = $root;
                $pageItems[] = $item;
            }

            // Each distinct root is looked up once, in a bounded page (<= 250).
            $knownLookup = array_fill_keys($this->knownRoots($pageRoots), true);
            foreach ($pageItems as $item) {
                if (isset($knownLookup[$item['cnpj_root']])) {
                    $knownCount++;
                } elseif (count($newItems) < $limit) {
                    $newItems[] = $item;
                }
            }

            // Counters describe every distinct candidate actually examined,
            // not a projected total of the national Receita dataset.
            if (count($newItems) >= $limit || $sourceRows < $pageSize) {
                break;
            }
        }

        return [
            'items' => $newItems,
            'discovered_count' => count($seenRoots),
            'known_count' => $knownCount,
            'new_count' => count($newItems),
            'dataset_version' => $datasetVersion,
            'filters' => $lastFilters,
        ];
    }

    /**
     * @param  list<string>  $roots
     * @return list<string>
     */
    private function knownRoots(
        array $roots
    ): array {
        if ($roots === []) {
            return [];
        }

        $companyRoots =
            Company::query()
                ->whereIn(
                    'cnpj_root',
                    $roots
                )
                ->pluck(
                    'cnpj_root'
                )
                ->map(
                    static fn (
                        mixed $value
                    ): string => (string) $value
                )
                ->all();

        $prospectedRoots =
            ImportItem::query()
                ->whereIn(
                    'cnpj_root',
                    $roots
                )
                ->whereHas(
                    'batch',
                    fn ($query) => $query->where(
                        'source_type',
                        'prospecting'
                    )
                )
                ->whereIn(
                    'status',
                    [
                        'ready',
                        'queued',
                        'processing',
                        'completed',
                        'existing',
                    ]
                )
                ->distinct()
                ->pluck(
                    'cnpj_root'
                )
                ->map(
                    static fn (
                        mixed $value
                    ): string => (string) $value
                )
                ->filter(
                    static fn (
                        string $value
                    ): bool => $value !== ''
                )
                ->values()
                ->all();

        return array_values(
            array_unique(
                array_merge(
                    $companyRoots,
                    $prospectedRoots,
                )
            )
        );
    }

    /**
     * @param  list<string>  $states
     * @param  list<string>  $cnaes
     * @param  list<string>|null  $sizeCodes
     * @return array{
     *     batch: ImportBatch|null,
     *     dispatched: int,
     *     preview: array{
     *         items: list<array<string, mixed>>,
     *         discovered_count: int,
     *         known_count: int,
     *         new_count: int,
     *         filters: array<string, mixed>
     *     }
     * }
     */
    public function execute(
        int $limit,
        array $states,
        array $cnaes,
        ?int $userId = null,
        ?float $minCapital = null,
        ?array $sizeCodes = null,
        int $offset = 0,
    ): array {
        $lockSeconds =
            max(
                30,
                (int) config(
                    'prospector.prospecting.execution_lock_seconds',
                    300
                )
            );

        $waitSeconds =
            max(
                1,
                min(
                    $lockSeconds - 1,
                    (int) config(
                        'prospector.prospecting.execution_lock_wait_seconds',
                        30
                    )
                )
            );

        /*
         * Lock global proposital.
         *
         * Locks diferentes por filtro não
         * resolveriam a concorrência porque
         * duas buscas diferentes podem encontrar
         * a mesma raiz empresarial.
         *
         * O lock cobre somente a região crítica:
         *
         * preview definitivo
         * +
         * persistência do ImportBatch/ImportItems.
         */
        $lock =
            Cache::lock(
                'prospecting:engine:execute',
                $lockSeconds,
            );

        try {
            /**
             * @var array{
             *     batch: ImportBatch|null,
             *     preview: array{
             *         items: list<array<string, mixed>>,
             *         discovered_count: int,
             *         known_count: int,
             *         new_count: int,
             *         filters: array<string, mixed>
             *     }
             * } $reservation
             */
            $reservation =
                $lock->block(
                    $waitSeconds,
                    fn (): array => $this
                        ->reserveProspectingBatch(
                            limit: $limit,

                            states: $states,

                            cnaes: $cnaes,

                            userId: $userId,

                            minCapital: $minCapital,

                            sizeCodes: $sizeCodes,

                            offset: $offset,
                        )
                );
        } catch (
            LockTimeoutException $exception
        ) {
            throw new RuntimeException(
                'Já existe uma execução do Motor de Prospecção reservando empresas. Aguarde alguns segundos e tente novamente.',
                previous: $exception,
            );
        }

        $batch =
            $reservation[
                'batch'
            ];

        $preview =
            $reservation[
                'preview'
            ];

        if (
            $batch === null
        ) {
            return [
                'batch' => null,

                'dispatched' => 0,

                'preview' => $preview,
            ];
        }

        /*
         * Neste ponto o lock já foi liberado.
         *
         * As raízes já estão persistidas no
         * banco, portanto outra execução passa
         * a enxergá-las em knownRoots().
         */
        $dispatched =
            $this->queue
                ->dispatchReady(
                    $batch
                );

        $this->queue
            ->refreshBatch(
                $batch->id
            );

        return [
            'batch' => $batch
                ->refresh(),

            'dispatched' => $dispatched,

            'preview' => $preview,
        ];
    }

    /**
     * Executa somente a região crítica da
     * reserva de prospects.
     *
     * O preview definitivo precisa ocorrer
     * dentro do mesmo lock usado para gravar
     * os ImportItems.
     *
     * @param  list<string>  $states
     * @param  list<string>  $cnaes
     * @param  list<string>|null  $sizeCodes
     * @return array{
     *     batch: ImportBatch|null,
     *     preview: array{
     *         items: list<array<string, mixed>>,
     *         discovered_count: int,
     *         known_count: int,
     *         new_count: int,
     *         filters: array<string, mixed>
     *     }
     * }
     */
    private function reserveProspectingBatch(
        int $limit,
        array $states,
        array $cnaes,
        ?int $userId = null,
        ?float $minCapital = null,
        ?array $sizeCodes = null,
        int $offset = 0,
    ): array {
        /*
         * Este é o preview decisivo.
         *
         * Ele acontece somente depois que
         * obtivemos o lock.
         */
        $preview =
            $this->preview(
                limit: $limit,

                states: $states,

                cnaes: $cnaes,

                minCapital: $minCapital,

                sizeCodes: $sizeCodes,

                offset: $offset,
            );

        if (
            $preview[
                'items'
            ] === []
        ) {
            return [
                'batch' => null,

                'preview' => $preview,
            ];
        }

        $cnpjs =
            array_map(
                static fn (
                    array $item
                ): string => (string)
                        $item[
                            'cnpj'
                        ],
                $preview[
                    'items'
                ]
            );

        /*
         * CnpjImportService persiste o batch
         * e os items em transação.
         *
         * Quando import() retorna, as raízes
         * já estão visíveis para a próxima
         * execução do motor.
         */
        $batch =
            $this->import
                ->import(
                    values: $cnpjs,

                    userId: $userId,

                    sourceType: 'prospecting',

                    filename: null,
                );

        $batch->update([
            'metadata' => [
                'prospecting' => [
                    'discovered_count' => $preview[
                            'discovered_count'
                        ],

                    'known_roots_count' => $preview[
                            'known_count'
                        ],

                    'new_candidates_count' => $preview[
                            'new_count'
                        ],

                    'filters' => $preview[
                            'filters'
                        ],

                    'limit' => $limit,

                    'offset' => $offset,

                    'generated_at' => now()
                        ->toIso8601String(),
                ],
            ],
        ]);

        return [
            'batch' => $batch,

            'preview' => $preview,
        ];
    }
}
