<?php

use App\Jobs\RefreshCompanyFromHubSpot;
use App\Models\Company;
use App\Models\CompanyCrmCheck;
use App\Models\CompanyExportIntelligence;
use App\Models\CompanyHubSpotLead;
use App\Models\CompanyLeadWorkState;
use App\Models\CompanySdrScore;
use App\Models\Establishment;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\HubSpotPipelineStage;
use App\Models\HubSpotTask;
use App\Models\User;
use App\Services\DashboardLeadMetricsService;
use App\Services\DashboardOwnedDealsService;
use App\Services\DashboardStageDrilldownService;
use App\Services\HubSpotCompanyLinkService;
use App\Services\HubSpotLeadReprospectingActionService;
use App\Services\HubSpotLeadReprospectingService;
use App\Services\HubSpotRealtimeHealthService;
use App\Services\LeadCrmSituationService;
use App\Services\LeadDueTaskExcelService;
use App\Services\LeadDueTaskQueueService;
use App\Services\LeadExportService;
use App\Services\LeadGlobalStageExcelService;
use App\Services\LeadOwnershipService;
use App\Services\LeadUnifiedExcelService;
use App\Services\Providers\ReceitaLocalCnpjGroupProvider;
use App\Support\Cnpj;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new class extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $priority = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $icp = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $crm = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $state = '';

    #[Url]
    public string $owner = '';

    #[Url]
    public string $dashboardCompany = '';

    #[Url]
    public string $dashboardView = '';

    #[Url]
    public string $dashboardStage = '';

    // EC_PROSPECTOR_V41_LEADS: filtro global disponivel somente para gestores.
    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $globalHubSpotStage = '';

    // EC_PROSPECTOR_V48: etapa selecionada SOMENTE na carteira pessoal.
    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $personalHubSpotStage = '';

    // EC_PROSPECTOR_V45_LEADS: seleção persiste no Livewire e respeita filtros/permissões.
    /** @var list<string> */
    public array $selectedLeadIds = [];

    /** @var list<string> */
    public array $selectedGlobalDealIds = [];

    // EC_PROSPECTOR_V54: tarefas selecionadas (IDs locais, revalidados no backend).
    /** @var list<string> */
    public array $selectedDueTaskIds = [];

    #[Url]
    public string $workStatus = '';

    #[Url]
    public string $crmSituation = '';

    #[Url]
    public string $taxRegime = '';

    #[Url] // EC_PROSPECTOR_V40_LEADS — permite abrir vencimentos pela URL do Dashboard
    public bool $dueActionOnly = false;

    // V55: permite abrir a fila filtrada diretamente pelo Dashboard.
    #[Url]
    public string $queueDuePeriod = '';

    #[Url]
    public string $followUp = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public string $dailyView = '';

    #[Url] // V60: restaurar filtro na volta do dossiê
    public bool $staleOnly = false;

    #[Url] // V60: restaurar filtro na volta do dossiê
    public bool $reprospectingReadyOnly = false;

    #[Url]
    public bool $hubSpotOnly = false;

    public ?int $linkingHubSpotCompanyId = null;

    public string $companyLinkSearch = '';

    /**
     * @var array<string, mixed>
     */
    public array $companyLinkReceitaPreview = [];

    public string $companyLinkReceitaError = '';

    public string $commercialActionMessage = '';

    public string $commercialActionError = '';

    /**
     * @var array<int, int>
     */
    public array $hubSpotRefreshRequestedAt = [];

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function hubSpotRealtimeHealth(): array
    {
        return app(
            HubSpotRealtimeHealthService::class
        )->snapshot();
    }

    public function isCommercialManager(): bool
    {
        $user =
            auth()->user();

        return $user instanceof User
            && $user
                ->isCommercialManager();
    }

    private function assertCanOperateLead(
        CompanyHubSpotLead $lead
    ): void {
        if (
            $this
                ->isCommercialManager()
        ) {
            return;
        }

        $userId =
            $this
                ->authenticatedUserId();

        abort_unless(
            $userId !== null,
            403
        );

        $allowed =
            CompanyLeadWorkState::query()
                ->where(
                    'company_id',
                    $lead->company_id
                )
                ->where(
                    'assigned_user_id',
                    $userId
                )
                ->exists();

        abort_unless(
            $allowed,
            403
        );
    }

    #[On('leads-topbar-search')]
    public function leadsTopbarSearch(string $term): void
    {
        $this->search = trim(mb_substr($term, 0, 120));
        $this->updatedSearch();
    }

    /** Somente empresas elegíveis e ainda não trabalhadas no HubSpot. */
    #[Computed]
    public function v15NewCount(): int
    {
        return app(LeadCrmSituationService::class)
            ->apply($this->operationalLeadQuery(), 'new')
            ->count();
    }

    /** Tarefas abertas vencidas ou previstas até o fim de hoje. */
    #[Computed]
    public function v15DueCount(): int
    {
        return $this->v242DueCounts['total'];
    }

    /**
     * LEADS_DUE_QUERY_REUSE_V242 — compatibilidade com os cards antigos.
     * EC_PROSPECTOR_V54: agora os números são de TAREFAS, e não de empresas.
     * Cada tarefa é contada uma vez, inclusive sem identidade fiscal confirmada.
     *
     * @return array{total:int,overdue:int,today:int}
     */
    #[Computed]
    public function v242DueCounts(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return ['total' => 0, 'overdue' => 0, 'today' => 0];
        }

        return app(LeadDueTaskQueueService::class)->counts($user);
    }

    /** @return LengthAwarePaginator<int, HubSpotTask> */
    #[Computed]
    public function dueHubSpotTasks(): LengthAwarePaginator
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $period = in_array($this->queueDuePeriod, ['overdue', 'today'], true)
            ? $this->queueDuePeriod : 'all';

        return app(LeadDueTaskQueueService::class)
            ->forUser($user, $period)
            ->orderBy('hubspot_tasks.due_at')
            ->orderBy('hubspot_tasks.id')
            ->paginate(20, ['*'], 'dueTaskPage');
    }

    /**
     * Duas faixas temporais exclusivas para os próximos vencimentos.
     *
     * @return array{overdue: int, today: int}
     */
    #[Computed]
    public function v17DueBreakdown(): array
    {
        $counts = $this->v242DueCounts;

        return [
            'overdue' => $counts['overdue'],
            'today' => $counts['today'],
        ];
    }

    public function applyV15TopCard(string $card): void
    {
        abort_unless(in_array($card, ['due', 'mine', 'new'], true), 422);
        $this->clearFilters();

        if ($card === 'due') {
            $this->dueActionOnly = true;
            $this->resetPage('dueTaskPage');
        } elseif ($card === 'mine') {
            $this->owner = 'mine';
        } else {
            $this->crmSituation = 'new';
        }

        $this->resetPage();
    }

    public function applyV15MoreShortcut(string $shortcut): void
    {
        abort_unless(in_array($shortcut, [
            'contacting', 'unscheduled', 'stale', 'ready', 'unassigned',
        ], true), 422);
        $this->clearFilters();

        match ($shortcut) {
            'contacting' => $this->applyQuickView('contacting'),
            'unscheduled' => $this->applyFollowUpView('unscheduled'),
            'stale' => $this->applyStaleView(),
            'ready' => $this->applyReprospectingReadyView(),
            'unassigned' => $this->applyOwnerView('unassigned'),
        };
    }

    public function updatedCrmSituation(): void
    {
        if ($this->crmSituation !== '' && ! in_array(
            $this->crmSituation,
            LeadCrmSituationService::SITUATIONS,
            true,
        )) {
            $this->crmSituation = '';
        }

        // A unificação não deve misturar filtros técnicos invisíveis.
        $this->crm = '';
        $this->workStatus = '';
        $this->followUp = '';
        $this->dailyView = '';
        $this->dueActionOnly = false;
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;
        $this->dashboardStage = '';
        $this->dashboardView = '';
        $this->hubSpotOnly = false;
        $this->resetPage();
        $this->resetPage('hubspotPage');
    }

    public function updatedTaxRegime(): void
    {
        if (! in_array($this->taxRegime, ['', 'mei', 'simples', 'nao_optante', 'desconhecido'], true)) {
            $this->taxRegime = '';
        }
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();

        $this->resetPage(
            'hubspotPage'
        );
    }

    public function updatedCompanyLinkSearch(): void
    {
        $this->companyLinkReceitaPreview = [];
        $this->companyLinkReceitaError = '';
    }

    public function updatedPriority(): void
    {
        $this->resetPage();
    }

    public function updatedIcp(): void
    {
        $this->resetPage();
    }

    public function updatedCrm(): void
    {
        if ($this->personalHubSpotStage !== '' && $this->crm !== 'stage:'.$this->personalHubSpotStage) {
            $this->personalHubSpotStage = '';
            $this->selectedGlobalDealIds = [];
        }
        $this->resetPage();

        $this->resetPage(
            'hubspotPage'
        );
    }

    public function updatedState(): void
    {
        $this->resetPage();

        $this->resetPage(
            'hubspotPage'
        );
    }

    public function updatedOwner(): void
    {
        $this->dailyView = '';
        // Evita etapa da carteira antiga quando o gestor troca de vendedor.
        if ($this->personalHubSpotStage !== '' || $this->globalHubSpotStage !== '') {
            $this->personalHubSpotStage = '';
            $this->globalHubSpotStage = '';
            $this->crm = '';
        }
        $this->selectedGlobalDealIds = [];
        unset($this->crmStageOptions);
        $this->resetPage();
        $this->resetPage('globalStageDealsPage');
    }

    public function updatedWorkStatus(): void
    {
        $this->dailyView = '';
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;

        if (
            $this->workStatus
            !== 'waiting'
        ) {
            $this->followUp = '';
        }

        $this->resetPage();
    }

    public function updatedFollowUp(): void
    {
        $this->dailyView = '';
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;

        if (
            $this->followUp
            !== ''
        ) {
            $this->workStatus =
                'waiting';
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset([
            'search',
            'priority',
            'icp',
            'crm',
            'crmSituation',
            'taxRegime',
            'dueActionOnly',
            'queueDuePeriod',
            'state',
            'owner',
            'dashboardView',
            'dashboardStage',
            'globalHubSpotStage',
            'personalHubSpotStage',
            'selectedLeadIds',
            'selectedGlobalDealIds',
            'selectedDueTaskIds',
            'dashboardCompany',
            'workStatus',
            'followUp',
            'dailyView',
            'staleOnly',
            'reprospectingReadyOnly',
            'hubSpotOnly',
            'linkingHubSpotCompanyId',
            'companyLinkSearch',
        ]);

        $this->resetPage();

        $this->resetPage(
            'hubspotPage'
        );
    }

    #[Computed]
    public function leads()
    {
        return $this
            ->filteredLeadsQuery()
            ->paginate(
                20
            );
    }

    private function filteredLeadsQuery()
    {

        $search =
            trim(
                $this->search
            );

        return Company::query()
            ->select(
                'companies.*'
            )
            ->leftJoin(
                'company_sdr_scores as sdr',
                'sdr.company_id',
                '=',
                'companies.id'
            )
            ->leftJoin(
                'company_hubspot_leads as work',
                'work.company_id',
                '=',
                'companies.id'
            )
            // A listagem comum mantém a regra original de elegibilidade.
            // Quando se abre uma etapa do gráfico, ela usa a fonte segura
            // dos negócios do usuário, inclusive recusados/descartados.
            ->when(
                $this->dashboardStage === '' && in_array($this->crmSituation, ['', 'new'], true),
                function ($query): void {
                    $query->when(! in_array($this->dashboardView, ['all', 'with_deal', 'overdue'], true), fn ($builder) => $builder->whereNotNull('sdr.company_id'))
                        ->where(function ($eligibleQuery): void {
                            $eligibleQuery->where('sdr.is_eligible', true)
                                ->orWhereNotNull('work.hubspot_deal_id');
                        });
                }
            )
            ->when(
                $this->dashboardStage !== '',
                function ($query): void {
                    $userId = (int) (auth()->id() ?? 0);
                    $companyIds = app(DashboardStageDrilldownService::class)
                        ->companyIdsForStage($userId, $this->dashboardStage);
                    $query->whereIn('companies.id', $companyIds);
                }
            )
            ->when(
                $this->dashboardView === 'active',
                function ($query): void {
                    $query->where(function ($statusQuery): void {
                        $statusQuery->whereNull('work.id')
                            ->orWhereIn('work.work_status', [
                                'new', 'contacting', 'waiting', 'future',
                            ]);
                    });
                }
            )
            ->when(
                $this->dashboardView === 'with_deal',
                fn ($query) => $query->whereIn('companies.id', app(DashboardLeadMetricsService::class)->withDealCompanyIds())
            )
            ->when(
                $this->dashboardView !== ''
                    && ! in_array($this->dashboardView, ['active', 'with_deal', 'all', 'overdue', 'stale90'], true),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->when(
                ! $this->isCommercialManager(),
                function ($query): void {
                    $userId =
                        $this
                            ->authenticatedUserId();

                    if ($userId === null) {
                        $query->whereRaw(
                            '1 = 0'
                        );

                        return;
                    }

                    $query->whereHas(
                        'leadWorkState',
                        fn ($ownerQuery) => $ownerQuery->where(
                            'assigned_user_id',
                            $userId
                        )
                    );
                }
            )
            ->with([
                'matrix',
                'icpScore',
                'crmCheck',
                'sdrScore',
                'exportIntelligence',
                'hubSpotLead',
                'leadWorkState.assignedUser',
            ])
            ->when(
                $search !== '',
                function ($query) use ($search) {
                    $normalized =
                        mb_strtolower(
                            $search
                        );

                    $cnpj =
                        preg_replace(
                            '/[^A-Z0-9]/i',
                            '',
                            mb_strtoupper(
                                $search
                            )
                        );

                    $query->where(
                        function ($subQuery) use (
                            $normalized,
                            $cnpj
                        ) {
                            $subQuery
                                ->whereRaw(
                                    'LOWER(companies.corporate_name) LIKE ?',
                                    [
                                        '%'
                                        .$normalized
                                        .'%',
                                    ]
                                )
                                ->orWhere(
                                    'companies.cnpj_root',
                                    'like',
                                    '%'.$cnpj.'%'
                                )
                                ->orWhereHas(
                                    'hubSpotCompanies',
                                    function ($hubSpotQuery) use (
                                        $normalized
                                    ): void {
                                        $hubSpotQuery->where(
                                            function ($aliasQuery) use (
                                                $normalized
                                            ): void {
                                                $aliasQuery
                                                    ->whereRaw(
                                                        "LOWER(COALESCE(name, '')) LIKE ?",
                                                        [
                                                            '%'
                                                            .$normalized
                                                            .'%',
                                                        ]
                                                    )
                                                    ->orWhereRaw(
                                                        "LOWER(COALESCE(domain, '')) LIKE ?",
                                                        [
                                                            '%'
                                                            .$normalized
                                                            .'%',
                                                        ]
                                                    );
                                            }
                                        );
                                    }
                                );
                        }
                    );
                }
            )
            ->when(
                $this->priority !== '',
                fn ($query) => $query->where(
                    'sdr.priority',
                    $this->priority
                )
            )
            ->when(
                $this->icp !== '',
                fn ($query) => $query->whereHas(
                    'icpScore',
                    fn ($icpQuery) => $icpQuery->where(
                        'grade',
                        $this->icp
                    )
                )
            )
            ->when(
                $this->crm !== '',
                function ($query): void {
                    $crmFilter =
                        trim(
                            $this->crm
                        );

                    /*
                     * stage:<nome>
                     *
                     * Filtra empresas que possuem
                     * pelo menos um negócio naquela
                     * etapa real do HubSpot.
                     */
                    if (
                        str_starts_with(
                            $crmFilter,
                            'stage:'
                        )
                    ) {
                        $stage =
                            trim(
                                substr(
                                    $crmFilter,
                                    6
                                )
                            );

                        if ($stage === '') {
                            return;
                        }

                        /*
                         * A etapa agora é filtrada
                         * diretamente pelo mirror
                         * dos negócios do HubSpot.
                         *
                         * Assim contagem e listagem
                         * usam a mesma fonte.
                         */
                        $stageIds = HubSpotPipelineStage::query()
                            ->where('stage_label', $stage)
                            ->whereNotNull('stage_id')
                            ->pluck('stage_id')
                            ->all();

                        $query->whereHas(
                            'hubSpotCompanies.commercialDeals',
                            static function ($dealQuery) use ($stage, $stageIds): void {
                                $dealQuery->where(function ($matching) use ($stage, $stageIds): void {
                                    $matching->where('hubspot_deals.stage_label', $stage);
                                    if ($stageIds !== []) {
                                        $matching->orWhereIn('hubspot_deals.stage_id', $stageIds);
                                    }
                                });
                            }
                        );

                        return;
                    }

                    /*
                     * Mantém os filtros antigos:
                     *
                     * not_found
                     * known
                     * prospected
                     * opportunity
                     * client
                     */
                    $query->whereHas(
                        'crmCheck',
                        fn ($crmQuery) => $crmQuery->where(
                            'status',
                            $crmFilter
                        )
                    );
                }
            )
            ->when(
                $this->crmSituation !== '',
                fn ($query) => app(LeadCrmSituationService::class)
                    ->apply($query, $this->crmSituation)
            )
            ->when(
                $this->taxRegime !== '',
                function ($query): void {
                    match ($this->taxRegime) {
                        'mei' => $query->where('companies.mei_option', true),
                        'simples' => $query->where('companies.simples_option', true)
                            ->where('companies.mei_option', false),
                        'nao_optante' => $query->where('companies.simples_option', false)
                            ->where('companies.mei_option', false),
                        'desconhecido' => $query->where(function ($missing): void {
                            $missing->whereNull('companies.simples_option')
                                ->orWhereNull('companies.mei_option');
                        }),
                        default => $query->whereRaw('1 = 0'),
                    };
                }
            )
            ->when(
                $this->dueActionOnly,
                fn ($query) => $this->applyV42DueQueue($query)
            )

            ->when(
                $this->dashboardView === 'overdue',
                fn ($query) => $query->whereIn('companies.id', app(DashboardLeadMetricsService::class)->overdueCompanyIds())
            )
            ->when(
                $this->dashboardView === 'stale90',
                fn ($query) => $query->whereIn('companies.id', app(DashboardLeadMetricsService::class)->staleCompanyIds())
            )
            ->when(
                $this->dashboardCompany !== '',
                function ($query): void {
                    if (! ctype_digit($this->dashboardCompany)) {
                        $query->whereRaw('1 = 0');

                        return;
                    }
                    $query->where('companies.id', (int) $this->dashboardCompany);
                }
            )
            ->when(
                $this->state !== '',
                fn ($query) => $query->whereHas(
                    'establishments',
                    fn ($establishmentQuery) => $establishmentQuery
                        ->where(
                            'state',
                            $this->state
                        )
                )
            )
            ->when(
                $this->owner !== '',
                function ($query): void {
                    if (
                        $this->owner
                        === 'mine'
                    ) {
                        $userId =
                            $this
                                ->authenticatedUserId();

                        if (
                            $userId === null
                        ) {
                            $query->whereRaw(
                                '1 = 0'
                            );

                            return;
                        }

                        $query->whereHas(
                            'leadWorkState',
                            fn ($ownerQuery) => $ownerQuery->where(
                                'assigned_user_id',
                                $userId
                            )
                        );

                        return;
                    }

                    if (
                        $this->owner
                        === 'unassigned'
                    ) {
                        $query->where(
                            function ($ownerQuery): void {
                                $ownerQuery
                                    ->whereDoesntHave(
                                        'leadWorkState'
                                    )
                                    ->orWhereHas(
                                        'leadWorkState',
                                        fn ($stateQuery) => $stateQuery
                                            ->whereNull(
                                                'assigned_user_id'
                                            )
                                    );
                            }
                        );

                        return;
                    }

                    if (
                        ctype_digit(
                            $this->owner
                        )
                    ) {
                        $query->whereHas(
                            'leadWorkState',
                            fn ($ownerQuery) => $ownerQuery->where(
                                'assigned_user_id',
                                (int) $this->owner
                            )
                        );
                    }
                }
            )

            ->when(
                $this->workStatus !== '' && ! ($this->dueActionOnly && $this->queueDuePeriod !== ''),
                function ($query): void {
                    if (
                        $this->workStatus
                        === 'new'
                    ) {
                        $query->where(
                            function ($statusQuery): void {
                                $statusQuery
                                    ->where(
                                        'work.work_status',
                                        'new'
                                    )
                                    ->orWhereNull(
                                        'work.id'
                                    );
                            }
                        );

                        return;
                    }

                    $query->where(
                        'work.work_status',
                        $this->workStatus
                    );
                }
            )
            ->when(
                $this->dailyView === 'today',
                function ($query): void {
                    $userId =
                        $this
                            ->authenticatedUserId();

                    if ($userId === null) {
                        $query->whereRaw(
                            '1 = 0'
                        );

                        return;
                    }

                    $query->whereHas(
                        'leadWorkState',
                        fn ($ownerQuery) => $ownerQuery->where(
                            'assigned_user_id',
                            $userId
                        )
                    );

                    $query->where(
                        function ($dailyQuery): void {
                            $dailyQuery
                                ->where(
                                    function ($waitingQuery): void {
                                        $waitingQuery
                                            ->where(
                                                'work.work_status',
                                                'waiting'
                                            )
                                            ->whereNotNull(
                                                'work.last_task_due_at'
                                            )
                                            ->where(
                                                'work.last_task_due_at',
                                                '<',
                                                now()
                                                    ->addDay()
                                                    ->startOfDay()
                                            );
                                    }
                                )
                                ->orWhere(
                                    'work.work_status',
                                    'contacting'
                                )
                                ->orWhere(
                                    function ($futureQuery): void {
                                        $futureQuery
                                            ->where(
                                                'work.work_status',
                                                'future'
                                            )
                                            ->whereNotNull(
                                                'work.last_task_due_at'
                                            )
                                            ->where(
                                                'work.last_task_due_at',
                                                '<',
                                                now()
                                                    ->addDay()
                                                    ->startOfDay()
                                            );
                                    }
                                );
                        }
                    );
                }
            )

            ->when(
                $this->followUp !== '' && ! ($this->dueActionOnly && $this->queueDuePeriod !== ''),
                function ($query): void {
                    $query->where(
                        'work.work_status',
                        'waiting'
                    );

                    if (
                        $this->followUp
                        === 'overdue'
                    ) {
                        $query
                            ->whereNotNull(
                                'work.last_task_due_at'
                            )
                            ->where(
                                'work.last_task_due_at',
                                '<',
                                now()
                            );

                        return;
                    }

                    if (
                        $this->followUp
                        === 'today'
                    ) {
                        $query
                            ->whereNotNull(
                                'work.last_task_due_at'
                            )
                            ->where(
                                'work.last_task_due_at',
                                '>=',
                                now()
                            )
                            ->where(
                                'work.last_task_due_at',
                                '<',
                                now()
                                    ->addDay()
                                    ->startOfDay()
                            );

                        return;
                    }

                    if (
                        $this->followUp
                        === 'upcoming'
                    ) {
                        $query
                            ->whereNotNull(
                                'work.last_task_due_at'
                            )
                            ->where(
                                'work.last_task_due_at',
                                '>=',
                                now()
                                    ->addDay()
                                    ->startOfDay()
                            );

                        return;
                    }

                    if (
                        $this->followUp
                        === 'unscheduled'
                    ) {
                        $query->whereNull(
                            'work.last_task_due_at'
                        );
                    }
                }
            )

            ->when(
                $this->staleOnly,
                function ($query): void {
                    $query
                        ->where(
                            'work.work_status',
                            'contacting'
                        )
                        ->whereNotNull(
                            'work.last_activity_at'
                        )
                        ->where(
                            'work.last_activity_at',
                            '<=',
                            now()->subDays(
                                $this->staleAfterDays()
                            )
                        );
                }
            )

            ->when(
                $this->reprospectingReadyOnly,
                function ($query): void {
                    $cooldownDays =
                        max(
                            1,
                            (int) config(
                                'prospector.crm.reprospecting_after_days',
                                180
                            )
                        );

                    $query->where(
                        function ($readyQuery) use (
                            $cooldownDays
                        ): void {
                            $readyQuery
                                ->where(
                                    function ($futureQuery): void {
                                        $futureQuery
                                            ->where(
                                                'work.work_status',
                                                'future'
                                            )
                                            ->whereNotNull(
                                                'work.last_task_due_at'
                                            )
                                            ->where(
                                                'work.last_task_due_at',
                                                '<=',
                                                now()
                                            );
                                    }
                                )
                                ->orWhere(
                                    function ($refusedQuery) use (
                                        $cooldownDays
                                    ): void {
                                        $refusedQuery
                                            ->where(
                                                'work.work_status',
                                                'refused'
                                            )
                                            ->whereNotNull(
                                                'work.work_status_changed_at'
                                            )
                                            ->where(
                                                'work.work_status_changed_at',
                                                '<=',
                                                now()->subDays(
                                                    $cooldownDays
                                                )
                                            );
                                    }
                                );
                        }
                    );
                }
            )

            /*
             * Fila operacional vinda do HubSpot:
             *
             * 0 - aguardando retorno
             * 1 - em contato
             * 2 - novo
             * 3 - descartado
             */
            /*
             * Ordem operacional:
             *
             * 0 - follow-up atrasado
             * 1 - follow-up para hoje
             * 2 - follow-up futuro
             * 3 - aguardando sem prazo
             * 4 - em contato
             * 5 - novos
             * 9 - descartados
             */
            ->orderByRaw(
                "
                CASE
                    WHEN work.work_status = 'waiting'
                        AND work.last_task_due_at IS NOT NULL
                        AND work.last_task_due_at < ?
                        THEN 0

                    WHEN work.work_status = 'waiting'
                        AND work.last_task_due_at IS NOT NULL
                        AND work.last_task_due_at >= ?
                        AND work.last_task_due_at < ?
                        THEN 1

                    WHEN work.work_status = 'waiting'
                        AND work.last_task_due_at IS NOT NULL
                        AND work.last_task_due_at >= ?
                        THEN 2

                    WHEN work.work_status = 'waiting'
                        THEN 3

                    WHEN work.work_status = 'contacting'
                        THEN 4

                    WHEN work.work_status = 'new'
                        OR work.id IS NULL
                        THEN 5

                    WHEN work.work_status = 'future'
                        THEN 6

                    WHEN work.work_status = 'refused'
                        THEN 7

                    WHEN work.work_status = 'converted'
                        THEN 8

                    WHEN work.work_status = 'discarded'
                        THEN 9

                    ELSE 8
                END
                ",
                [
                    now(),
                    now(),
                    today()->addDay(),
                    today()->addDay(),
                ]
            )
            ->orderBy(
                'work.last_task_due_at'
            )
            ->orderByDesc(
                'sdr.score'
            )
            ->orderBy(
                'companies.corporate_name'
            );

    }

    /**
     * IDs de seleção são não-confiáveis até serem validados no backend.
     * A autorização está nas queries filtradas e nunca é ampliada pelo ID enviado.
     *
     * @param  array<mixed>  $values
     * @return list<int>
     */
    private function selectedExportIdsV45(array $values): array
    {
        abort_if(count($values) > 3000, 422);
        $result = [];
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '' || ! ctype_digit($value)) {
                continue;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($id) && $id > 0) {
                $result[$id] = $id;
            }
        }

        return array_values($result);
    }

    public function exportExcel(
        LeadExportService $service,
    ): StreamedResponse {
        unset($service); // legacy injection preservada para integracoes/testes antigos.

        // EC_PROSPECTOR_V54: Excel de tarefas individuais (inclui sem CNPJ).
        if ($this->dueActionOnly) {
            $user = auth()->user();
            abort_unless($user instanceof User, 403);
            $ids = $this->selectedExportIdsV45($this->selectedDueTaskIds);
            $period = in_array($this->queueDuePeriod, ['overdue', 'today'], true)
                ? $this->queueDuePeriod : 'all';
            $tasks = app(LeadDueTaskQueueService::class)
                ->forUser($user, $period)
                ->when($this->selectedDueTaskIds !== [], static function ($query) use ($ids): void {
                    if ($ids === []) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereIn('hubspot_tasks.id', $ids);
                    }
                })
                ->orderBy('hubspot_tasks.due_at')->orderBy('hubspot_tasks.id')->get();

            return app(LeadDueTaskExcelService::class)->excel($tasks);
        }

        if ($this->globalHubSpotStage !== '' || $this->personalHubSpotStage !== '') {
            if ($this->globalHubSpotStage !== '') {
                abort_unless($this->isCommercialManager(), 403);
            }
            $ids = $this->selectedExportIdsV45($this->selectedGlobalDealIds);
            $deals = ($this->globalHubSpotStage !== '' ? $this->globalHubSpotStageQuery() : $this->personalHubSpotStageQuery())
                ->when($this->selectedGlobalDealIds !== [], static function ($query) use ($ids): void {
                    if ($ids === []) {
                        $query->whereRaw('1 = 0');

                        return;
                    }
                    $query->whereIn('hubspot_deals.id', $ids);
                })
                ->with(['companies.prospectorCompany.matrix', 'stage'])
                ->get();

            return app(LeadGlobalStageExcelService::class)
                ->excel($deals, $this->globalHubSpotStage !== '' ? $this->globalHubSpotStage : $this->personalHubSpotStage);
        }

        $ids = $this->selectedExportIdsV45($this->selectedLeadIds);
        $companies = $this->hubSpotOnly ? collect() : $this->filteredLeadsQuery()
            ->when($this->selectedLeadIds !== [], static function ($query) use ($ids): void {
                if ($ids === []) {
                    $query->whereRaw('1 = 0');

                    return;
                }
                $query->whereIn('companies.id', $ids);
            })
            ->with('establishments')->get();

        // Reaproveita a mesma consulta do CRM sem CNPJ que alimenta a tela.
        // Quando há seleção fiscal, não incluir registros CRM-only extras.
        $crmOnly = $this->filteredCrmOnlyQuery()
            ->when($this->selectedLeadIds !== [], static fn ($q) => $q->whereRaw('1 = 0'))
            ->with(['deals', 'contacts', 'tasks'])->get();

        return app(LeadUnifiedExcelService::class)
            ->excel($companies, $crmOnly);
    }

    public function openCompanyLink(
        int $hubSpotCompanyId
    ): void {
        abort_unless(
            $this->isCommercialManager(),
            403
        );

        HubSpotCompany::query()
            ->whereNull(
                'company_id'
            )
            ->findOrFail(
                $hubSpotCompanyId
            );

        $this->linkingHubSpotCompanyId =
            $hubSpotCompanyId;

        $this->companyLinkSearch = '';

        $this->companyLinkReceitaPreview = [];
        $this->companyLinkReceitaError = '';

        $this->commercialActionError = '';
        $this->commercialActionMessage = '';
    }

    public function closeCompanyLink(): void
    {
        $this->linkingHubSpotCompanyId =
            null;

        $this->companyLinkSearch = '';
    }

    #[Computed]
    public function linkingHubSpotCompany(): ?HubSpotCompany
    {
        if (
            ! $this->isCommercialManager()
            || $this->linkingHubSpotCompanyId
                === null
        ) {
            return null;
        }

        return HubSpotCompany::query()
            ->whereNull(
                'company_id'
            )
            ->find(
                $this->linkingHubSpotCompanyId
            );
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companyLinkCandidates(): Collection
    {
        if (
            ! $this->isCommercialManager()
            || $this->linkingHubSpotCompanyId
                === null
        ) {
            return new Collection;
        }

        $search =
            trim(
                $this->companyLinkSearch
            );

        if (
            mb_strlen(
                $search
            ) < 2
        ) {
            return new Collection;
        }

        $normalized =
            mb_strtolower(
                $search
            );

        $cnpj =
            preg_replace(
                '/[^A-Z0-9]/i',
                '',
                mb_strtoupper(
                    $search
                )
            )
            ?? '';

        return Company::query()
            ->with(
                'matrix'
            )
            ->where(
                function ($query) use (
                    $normalized,
                    $cnpj
                ): void {
                    $query
                        ->whereRaw(
                            "LOWER(COALESCE(corporate_name, '')) LIKE ?",
                            [
                                '%'
                                .$normalized
                                .'%',
                            ]
                        );

                    if ($cnpj !== '') {
                        $query->orWhere(
                            'cnpj_root',
                            'like',
                            '%'.$cnpj.'%'
                        );
                    }

                    $query->orWhereHas(
                        'establishments',
                        function ($establishmentQuery) use (
                            $normalized,
                            $cnpj
                        ): void {
                            $establishmentQuery
                                ->where(
                                    function ($searchQuery) use (
                                        $normalized,
                                        $cnpj
                                    ): void {
                                        $searchQuery
                                            ->whereRaw(
                                                "LOWER(COALESCE(fantasy_name, '')) LIKE ?",
                                                [
                                                    '%'
                                                    .$normalized
                                                    .'%',
                                                ]
                                            );

                                        if ($cnpj !== '') {
                                            $searchQuery
                                                ->orWhere(
                                                    'cnpj',
                                                    'like',
                                                    '%'
                                                    .$cnpj
                                                    .'%'
                                                );
                                        }
                                    }
                                );
                        }
                    );
                }
            )
            ->orderBy(
                'corporate_name'
            )
            ->limit(
                12
            )
            ->get();
    }

    public function lookupCompanyLinkReceita(
        ReceitaLocalCnpjGroupProvider $provider,
    ): void {
        abort_unless(
            $this->isCommercialManager(),
            403
        );

        $this->companyLinkReceitaPreview = [];
        $this->companyLinkReceitaError = '';

        $cnpj =
            Cnpj::normalize(
                $this->companyLinkSearch
            );

        if (! Cnpj::isValid($cnpj)) {
            $this->companyLinkReceitaError =
                'Informe um CNPJ válido com 14 caracteres.';

            return;
        }

        $root =
            Cnpj::root(
                $cnpj
            );

        $existing =
            Company::query()
                ->where(
                    'cnpj_root',
                    $root
                )
                ->first();

        if ($existing !== null) {
            $this->companyLinkReceitaError =
                'Esta raiz de CNPJ já existe no Prospector. Use a empresa encontrada acima para fazer o vínculo.';

            return;
        }

        try {
            $data =
                $provider->lookupRoot(
                    $root
                );

            $companyData =
                $data[
                    'company'
                ]
                ?? [];

            $establishments =
                $data[
                    'establishments'
                ]
                ?? [];

            if (
                ! is_array($companyData)
                || ! is_array($establishments)
            ) {
                $this->companyLinkReceitaError =
                    'A Receita retornou dados inválidos.';

                return;
            }

            $selected = null;

            foreach ($establishments as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $establishment =
                    $item[
                        'establishment'
                    ]
                    ?? null;

                if (! is_array($establishment)) {
                    continue;
                }

                $candidateCnpj =
                    Cnpj::normalize(
                        (string) (
                            $establishment[
                                'cnpj'
                            ]
                            ?? ''
                        )
                    );

                if ($candidateCnpj === $cnpj) {
                    $selected =
                        $establishment;

                    break;
                }
            }

            if ($selected === null) {
                $this->companyLinkReceitaError =
                    'O CNPJ informado não foi encontrado dentro da raiz retornada pela Receita.';

                return;
            }

            $this->companyLinkReceitaPreview = [
                'cnpj' => $cnpj,

                'cnpj_formatted' => Cnpj::format(
                    $cnpj
                ),

                'cnpj_root' => $root,

                'corporate_name' => trim(
                    (string) (
                        $companyData[
                            'corporate_name'
                        ]
                        ?? ''
                    )
                ),

                'fantasy_name' => trim(
                    (string) (
                        $selected[
                            'fantasy_name'
                        ]
                        ?? ''
                    )
                ),

                'municipality_name' => trim(
                    (string) (
                        $selected[
                            'municipality_name'
                        ]
                        ?? ''
                    )
                ),

                'state' => trim(
                    (string) (
                        $selected[
                            'state'
                        ]
                        ?? ''
                    )
                ),

                'registration_status' => trim(
                    (string) (
                        $selected[
                            'registration_status'
                        ]
                        ?? ''
                    )
                ),

                'type' => trim(
                    (string) (
                        $selected[
                            'type'
                        ]
                        ?? ''
                    )
                ),

                'establishment_count' => count(
                    $establishments
                ),
            ];
        } catch (Throwable $exception) {
            report(
                $exception
            );

            $this->companyLinkReceitaError =
                'Não foi possível consultar a Receita: '
                .$exception->getMessage();
        }
    }

    public function importAndLinkHubSpotCompany(
        HubSpotCompanyLinkService $service,
    ): void {
        abort_unless(
            $this->isCommercialManager(),
            403
        );

        $this->commercialActionMessage = '';
        $this->commercialActionError = '';

        if (
            $this->linkingHubSpotCompanyId
            === null
        ) {
            $this->commercialActionError =
                'Selecione primeiro uma empresa do HubSpot.';

            return;
        }

        $cnpj =
            Cnpj::normalize(
                (string) (
                    $this->companyLinkReceitaPreview[
                        'cnpj'
                    ]
                    ?? ''
                )
            );

        if (! Cnpj::isValid($cnpj)) {
            $this->commercialActionError =
                'Consulte e valide o CNPJ na Receita antes de importar.';

            return;
        }

        $hubSpotCompany =
            HubSpotCompany::query()
                ->whereNull(
                    'company_id'
                )
                ->find(
                    $this->linkingHubSpotCompanyId
                );

        if ($hubSpotCompany === null) {
            $this->commercialActionError =
                'Este registro já foi vinculado ou não existe mais.';

            $this->closeCompanyLink();

            return;
        }

        $hubSpotName =
            trim(
                (string)
                $hubSpotCompany->name
            );

        try {
            $lead =
                $service->importAndLink(
                    hubSpotCompany: $hubSpotCompany,

                    cnpj: $cnpj,
                );

            $company =
                Company::query()
                    ->findOrFail(
                        $lead->company_id
                    );

            $this->commercialActionMessage =
                'Empresa importada e vinculada: '
                .(
                    $hubSpotName !== ''
                        ? $hubSpotName
                        : 'Empresa HubSpot'
                )
                .' → '
                .$company->corporate_name
                .'.';

            $this->closeCompanyLink();

            $this->resetPage();

            $this->resetPage(
                'hubspotPage'
            );
        } catch (DomainException $exception) {
            $this->commercialActionError =
                $exception->getMessage();
        } catch (Throwable $exception) {
            report(
                $exception
            );

            $this->commercialActionError =
                'Não foi possível importar e vincular a empresa: '
                .$exception->getMessage();
        }
    }

    public function linkHubSpotCompany(
        int $companyId,
        HubSpotCompanyLinkService $service,
    ): void {
        abort_unless(
            $this->isCommercialManager(),
            403
        );

        $this->commercialActionMessage = '';
        $this->commercialActionError = '';

        if (
            $this->linkingHubSpotCompanyId
            === null
        ) {
            $this->commercialActionError =
                'Selecione primeiro uma empresa do HubSpot.';

            return;
        }

        $hubSpotCompany =
            HubSpotCompany::query()
                ->whereNull(
                    'company_id'
                )
                ->find(
                    $this->linkingHubSpotCompanyId
                );

        if ($hubSpotCompany === null) {
            $this->commercialActionError =
                'Este registro já foi vinculado ou não existe mais.';

            $this->closeCompanyLink();

            return;
        }

        $company =
            Company::query()
                ->findOrFail(
                    $companyId
                );

        $hubSpotName =
            trim(
                (string)
                $hubSpotCompany->name
            );

        try {
            $service->link(
                hubSpotCompany: $hubSpotCompany,

                company: $company,
            );

            $this->commercialActionMessage =
                'Vínculo confirmado: '
                .(
                    $hubSpotName !== ''
                        ? $hubSpotName
                        : 'Empresa HubSpot'
                )
                .' → '
                .$company->corporate_name
                .'.';

            $this->closeCompanyLink();

            $this->resetPage();

            $this->resetPage(
                'hubspotPage'
            );
        } catch (DomainException $exception) {
            $this->commercialActionError =
                $exception->getMessage();
        } catch (Throwable $exception) {
            report(
                $exception
            );

            $this->commercialActionError =
                'Não foi possível concluir o vínculo da empresa.';
        }
    }

    #[Computed]
    public function hubSpotOnlyOpenCount(): int
    {
        if (
            ! $this
                ->isCommercialManager()
        ) {
            return 0;
        }

        return HubSpotCompany::query()
            ->whereNull(
                'company_id'
            )
            ->whereHas(
                'deals',
                fn ($query) => $query->where(
                    'is_closed',
                    false
                )
            )
            ->count();
    }

    // EXCEL_CRM_QUERY_PARITY_V18_5
    // Query-base usada pela listagem paginada e pela exportação completa.
    private function filteredCrmOnlyQuery()
    {
        $search =
            trim(
                $this->search
            );

        $query =
            HubSpotCompany::query()
                ->whereNull(
                    'company_id'
                );

        /*
         * Registros sem Company ainda não possuem
         * carteira/responsável local.
         *
         * Até criarmos esse vínculo explicitamente,
         * somente gestores podem visualizá-los.
         */
        if (
            ! $this
                ->isCommercialManager()
        ) {
            $query->whereRaw(
                '1 = 0'
            );
        }

        /*
         * No funcionamento normal não misturamos os
         * registros CRM-only com os leads fiscais.
         *
         * Eles aparecem:
         *
         * - quando o gestor ativa "CRM sem CNPJ";
         * - quando uma busca encontra um registro
         *   existente apenas no HubSpot.
         */
        if (
            ! $this->hubSpotOnly && $search === '' && $this->dashboardStage === '' && ! str_starts_with($this->crm, 'stage:')
        ) {
            $query->whereRaw(
                '1 = 0'
            );
        }

        /*
         * A visão CRM sem CNPJ representa a fila
         * comercial ainda ativa.
         */
        if ($this->hubSpotOnly && $search === '') {
            $query->whereHas(
                'deals',
                fn ($dealQuery) => $dealQuery
                    ->where(
                        'is_closed',
                        false
                    )
            );
        } elseif (! $this->hubSpotOnly && $search === '') {
            /*
             * Na busca textual também permitimos
             * encontrar histórico encerrado.
             */
            $query->whereHas(
                'deals'
            );
        }

        if ($search !== '') {
            $normalized =
                mb_strtolower(
                    $search
                );

            $query->where(
                function ($searchQuery) use (
                    $normalized
                ): void {
                    $searchQuery
                        ->whereRaw(
                            "LOWER(COALESCE(name, '')) LIKE ?",
                            [
                                '%'
                                .$normalized
                                .'%',
                            ]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(domain, '')) LIKE ?",
                            [
                                '%'
                                .$normalized
                                .'%',
                            ]
                        )
                        ->orWhere('hubspot_id', 'like', '%'.$normalized.'%');
                }
            );
        }

        /*
         * Estado pode ser utilizado diretamente
         * no espelho HubSpot.
         */
        if ($this->state !== '') {
            $query->where(
                'state',
                $this->state
            );
        }

        /*
         * Se o filtro selecionado for uma etapa
         * real do HubSpot, também o aplicamos aos
         * registros sem CNPJ.
         */
        $crmFilter =
            trim(
                $this->crm
            );

        if (
            str_starts_with(
                $crmFilter,
                'stage:'
            )
        ) {
            $stage =
                trim(
                    substr(
                        $crmFilter,
                        6
                    )
                );

            if ($stage !== '') {
                $stageIds = HubSpotPipelineStage::query()
                    ->where('stage_label', $stage)
                    ->whereNotNull('stage_id')
                    ->pluck('stage_id')
                    ->all();
                $query->whereHas('deals', static function ($dealQuery) use ($stage, $stageIds): void {
                    $dealQuery->where(static function ($match) use ($stage, $stageIds): void {
                        $match->where('hubspot_deals.stage_label', $stage);
                        if ($stageIds !== []) {
                            $match->orWhereIn('hubspot_deals.stage_id', $stageIds);
                        }
                    });
                });
            }
        }

        if ($this->dashboardStage !== '') {
            $ids = app(DashboardOwnedDealsService::class)
                ->crmOnlyIdsForStage((int) auth()->id(), $this->dashboardStage);
            $query->whereIn('hubspot_companies.id', $ids);
        }

        // Filtros de CNPJ, score e carteira não se aplicam a CRM sem CNPJ.
        // O exportador já recusava esses resultados; a lista usa a mesma regra.
        if (
            $this->priority !== ''
            || $this->icp !== ''
            || $this->dashboardCompany !== ''
            || ($this->owner !== '' && $this->dashboardStage === '')
        ) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    #[Computed]
    public function hubSpotOnlyLeads()
    {
        return $this->filteredCrmOnlyQuery()
            ->with([
                'deals' => fn ($dealQuery) => $dealQuery
                    ->orderBy(
                        'is_closed'
                    )
                    ->orderByDesc(
                        'last_activity_at'
                    )
                    ->orderBy(
                        'name'
                    ),

                'contacts',

                'activities' => fn ($activityQuery) => $activityQuery
                    ->where(
                        'hubspot_activities.is_deleted',
                        false
                    )
                    ->orderByDesc(
                        'occurred_at'
                    ),
            ])
            ->orderByRaw(
                "
                CASE
                    WHEN name IS NULL
                        OR TRIM(name) = ''
                        THEN 1
                    ELSE 0
                END
                "
            )
            ->orderBy(
                'name'
            )
            ->paginate(
                20,
                ['*'],
                'hubspotPage'
            );
    }

    public function applyHubSpotOnlyView(): void
    {
        abort_unless(
            $this->isCommercialManager(),
            403
        );

        $this->hubSpotOnly =
            ! $this->hubSpotOnly;

        if ($this->hubSpotOnly) {
            /*
             * Estes filtros dependem de Company,
             * ICP, score ou carteira local.
             *
             * Não devem excluir silenciosamente
             * registros CRM-only.
             */
            $this->priority = '';
            $this->icp = '';
            $this->owner = '';
            $this->workStatus = '';
            $this->followUp = '';
            $this->dailyView = '';
            $this->staleOnly = false;
            $this->reprospectingReadyOnly = false;
        }

        $this->resetPage();

        $this->resetPage(
            'hubspotPage'
        );
    }

    /**
     * Etapas reais encontradas nos negócios
     * armazenados a partir do HubSpot.
     *
     * @return list<array{
     *     label: string,
     *     count: int
     * }>
     */
    /**
     * Etapas REAIS dos negócios atualmente
     * preservados no mirror do HubSpot.
     *
     * Não usamos mais CompanyCrmCheck.metadata
     * como fonte para esta visão porque ele é
     * uma projeção derivada.
     *
     * O mirror hubspot_deals é atualizado pelos
     * webhooks e representa melhor o estado atual.
     *
     * @return list<array{
     *     label: string,
     *     count: int
     * }>
     */
    /**
     * Todas as etapas do HubSpot, de TODOS os negócios do espelho local.
     * Independe dos filtros comerciais, das pessoas e dos vínculos por CNPJ.
     * Totais globais são visíveis somente à gestão, por autorização.
     *
     * @return list<array{label: string, count: int}>
     */
    /**
     * Exibe a configuração real das etapas do espelho HubSpot, inclusive
     * as que ainda não possuem negócios associados (contagem real = 0).
     * Os três estágios solicitados são garantia de apresentação, não
     * registros ou negócios artificiais.
     *
     * @param  list<array{label: string, count: int}>  $stages
     * @return list<array{label: string, count: int}>
     */
    private function withMissingHubSpotStages(array $stages): array
    {
        $result = [];

        foreach ($stages as $stage) {
            $label = trim($stage['label']);
            if ($label === '' || in_array(mb_strtolower($label), ['início do teste', 'inicio do teste', 'início de teste', 'inicio de teste'], true)) {
                continue;
            }
            $key = mb_strtolower($label);
            if (isset($result[$key])) {
                $result[$key]['count'] += (int) $stage['count'];
            } else {
                $result[$key] = [
                    'label' => $label,
                    'count' => (int) $stage['count'],
                ];
            }
        }

        // Cadastro de etapas espelhado do HubSpot: não depende de haver
        // negócios ativos em cada uma.
        $registered = HubSpotPipelineStage::query()
            ->whereNotNull('stage_label')
            ->orderBy('display_order')
            ->pluck('stage_label')
            ->all();

        // Estas etapas fazem parte do pipeline comercial configurado.
        // Se não existem negócios nessa etapa, exibimos ZERO — nunca
        // usamos uma contagem fictícia.
        $required = [
            'Reunião Agendada',
            'Aceite da proposta',
            'Contrato Assinado',
        ];

        foreach (array_merge($registered, $required) as $label) {
            if (! is_string($label)) {
                continue;
            }
            $label = trim($label);
            if ($label === '' || in_array(mb_strtolower($label), ['início do teste', 'inicio do teste', 'início de teste', 'inicio de teste'], true)) {
                continue;
            }
            $key = mb_strtolower($label);
            if (! isset($result[$key])) {
                $result[$key] = ['label' => $label, 'count' => 0];
            }
        }

        return array_values($result);
    }

    /**
     * Visão GERENCIAL, sem filtro de responsável nem exigência de CNPJ.
     * A etapa é resolvida primeiro pelo ID REAL do HubSpot, não pelo label
     * antigo do CSV, que pode ter ficado desatualizado durante o túnel offline.
     * Contamos negócios distintos, inclusive sem Company fiscal.
     *
     * @return list<array{label:string,count:int}>
     */
    #[Computed]
    public function globalHubSpotStageOptions(): array
    {
        if (! $this->isCommercialManager()) {
            return [];
        }

        $catalog = HubSpotPipelineStage::query()
            ->whereNotNull('stage_id')
            ->get(['pipeline_id', 'stage_id', 'stage_label'])
            ->mapWithKeys(static function (HubSpotPipelineStage $stage): array {
                return [trim((string) $stage->pipeline_id).'|'.trim((string) $stage->stage_id) => trim((string) $stage->stage_label)];
            });

        $rows = HubSpotDeal::query()
            ->select(['pipeline_id', 'stage_id', 'stage_label'])
            ->selectRaw('COUNT(DISTINCT hubspot_deals.id) AS total')
            ->groupBy('pipeline_id', 'stage_id', 'stage_label')
            ->get();
        $counts = [];
        foreach ($rows as $row) {
            $code = trim((string) $row->pipeline_id).'|'.trim((string) $row->stage_id);
            $label = trim((string) ($catalog->get($code) ?: $row->stage_label ?: 'Sem etapa'));
            $key = mb_strtolower($label);
            if (! isset($counts[$key])) {
                $counts[$key] = ['label' => $label, 'count' => 0];
            }
            $counts[$key]['count'] += (int) $row->getAttribute('total');
        }

        return $this->withMissingHubSpotStages(array_values($counts));
    }

    /**
     * Pipeline LOCAL pessoal. Permanece restrito às empresas atribuídas;
     * o catálogo corrige o rótulo sem abrir acesso a outras carteiras.
     *
     * @return list<array{label:string,count:int}>
     */
    /** Carteira usada nos cards e no clique da etapa: gestor pode escolher qualquer vendedor. */
    private function effectivePipelineOwnerId(): ?int
    {
        $mine = $this->authenticatedUserId();
        if (! $this->isCommercialManager() || $this->owner === '' || $this->owner === 'mine') {
            return $mine;
        }
        if ($this->owner === 'unassigned') {
            return null;
        }

        return ctype_digit($this->owner) && (int) $this->owner > 0
            ? (int) $this->owner : null;
    }

    #[Computed]
    public function crmStageOptions(): array
    {
        $userId = $this->effectivePipelineOwnerId();
        if ($userId === null) {
            return [];
        }

        $ownedCompanies = CompanyLeadWorkState::query()
            ->select('company_id')
            ->where('assigned_user_id', $userId);
        $catalog = HubSpotPipelineStage::query()
            ->whereNotNull('stage_id')
            ->get(['pipeline_id', 'stage_id', 'stage_label'])
            ->mapWithKeys(static function (HubSpotPipelineStage $stage): array {
                return [trim((string) $stage->pipeline_id).'|'.trim((string) $stage->stage_id) => trim((string) $stage->stage_label)];
            });

        $rows = HubSpotDeal::query()
            ->whereHas('commercialCompanies', static function ($query) use ($ownedCompanies): void {
                $query->trustedFiscalLink()
                    ->whereIn('hubspot_companies.company_id', $ownedCompanies);
            })
            ->select(['pipeline_id', 'stage_id', 'stage_label'])
            ->selectRaw('COUNT(DISTINCT hubspot_deals.id) AS total')
            ->groupBy('pipeline_id', 'stage_id', 'stage_label')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $code = trim((string) $row->pipeline_id).'|'.trim((string) $row->stage_id);
            $label = trim((string) ($catalog->get($code) ?: $row->stage_label));
            if ($label === '') {
                continue;
            }
            $key = mb_strtolower($label);
            if (! isset($counts[$key])) {
                $counts[$key] = ['label' => $label, 'count' => 0];
            }
            $counts[$key]['count'] += (int) $row->getAttribute('total');
        }

        return $this->withMissingHubSpotStages(array_values($counts));
    }

    #[Computed]
    public function states()
    {
        return Establishment::query()
            ->whereNotNull('state')
            ->where('state', '!=', '')
            ->select('state')
            ->distinct()
            ->orderBy('state')
            ->pluck('state');
    }

    #[Computed]
    public function eligibleCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'sdr.is_eligible',
                true
            )
            ->count();
    }

    #[Computed]
    public function veryHighCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'sdr.is_eligible',
                true
            )
            ->where(
                'sdr.priority',
                'very_high'
            )
            ->count();
    }

    #[Computed]
    public function highCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'sdr.is_eligible',
                true
            )
            ->where(
                'sdr.priority',
                'high'
            )
            ->count();
    }

    public function workStatusLabel(
        ?string $status
    ): string {
        return match ($status) {
            'contacting' => 'Em contato',

            'waiting' => 'Aguardando retorno',

            'future' => 'Oportunidade futura',

            'known' => 'Conhecido',

            'client' => 'Cliente',

            'reprospecting' => 'Reprospecção',

            'refused' => 'Recusou',

            'converted' => 'Cliente',

            'discarded' => 'Descartado',

            default => 'Novo',
        };
    }

    public function workStatusClass(
        ?string $status
    ): string {
        return match ($status) {
            'contacting' => 'text-cyan-300',

            'waiting' => 'text-amber-300',

            'future' => 'text-violet-300',

            'reprospecting' => 'text-rose-300',

            'refused' => 'text-rose-300',

            'converted' => 'text-emerald-300',

            'discarded' => 'text-red-300',

            default => 'text-emerald-300',
        };
    }

    private function authenticatedUserId(): ?int
    {
        $userId =
            auth()->id();

        return is_numeric(
            $userId
        )
            ? (int) $userId
            : null;
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function salesUsers()
    {
        return User::query()
            ->whereNotNull(
                'email_verified_at'
            )
            ->orderBy(
                'name'
            )
            ->get([
                'id',
                'name',
            ]);
    }

    #[Computed]
    public function myLeadsCount(): int
    {
        $userId =
            $this
                ->authenticatedUserId();

        if ($userId === null) {
            return 0;
        }

        return $this
            ->operationalLeadQuery()
            ->whereHas(
                'leadWorkState',
                fn ($query) => $query->where(
                    'assigned_user_id',
                    $userId
                )
            )
            ->count();
    }

    #[Computed]
    public function unassignedCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                function ($query): void {
                    $query
                        ->whereDoesntHave(
                            'leadWorkState'
                        )
                        ->orWhereHas(
                            'leadWorkState',
                            fn ($stateQuery) => $stateQuery
                                ->whereNull(
                                    'assigned_user_id'
                                )
                        );
                }
            )
            ->count();
    }

    public function applyOwnerView(
        string $view
    ): void {
        abort_unless(
            $this
                ->isCommercialManager(),
            403
        );

        $this->dailyView = '';

        if (
            ! in_array(
                $view,
                [
                    'mine',
                    'unassigned',
                ],
                true
            )
        ) {
            $view = '';
        }

        $this->owner =
            $this->owner === $view
                ? ''
                : $view;

        $this->resetPage();
    }

    public function verifyHubSpotNow(
        int $companyId
    ): void {
        $company =
            Company::query()
                ->with(
                    'hubSpotLead'
                )
                ->findOrFail(
                    $companyId
                );

        $lead =
            $company->hubSpotLead;

        abort_unless(
            $lead instanceof CompanyHubSpotLead,
            404
        );

        $this->assertCanOperateLead(
            $lead
        );

        if (
            trim(
                (string)
                $lead->hubspot_company_id
            ) === ''
        ) {
            $this->commercialActionError =
                'Esta empresa ainda não possui '
                .'vínculo válido com o HubSpot.';

            return;
        }

        $this->commercialActionError =
            '';

        $this->hubSpotRefreshRequestedAt[
            $companyId
        ] =
            now()->getTimestamp();

        RefreshCompanyFromHubSpot::dispatch(
            $companyId
        );
    }

    public function assignOwner(
        int $companyId,
        string $userId,
        LeadOwnershipService $service,
    ): void {
        abort_unless(
            $this
                ->isCommercialManager(),
            403
        );

        $this->commercialActionMessage = '';
        $this->commercialActionError = '';

        $company =
            Company::query()
                ->findOrFail(
                    $companyId
                );

        $userId =
            trim(
                $userId
            );

        $owner = null;

        if ($userId !== '') {
            if (
                ! ctype_digit(
                    $userId
                )
            ) {
                $this->commercialActionError =
                    'Responsável inválido.';

                return;
            }

            $owner =
                User::query()
                    ->whereNotNull(
                        'email_verified_at'
                    )
                    ->find(
                        (int) $userId
                    );

            if ($owner === null) {
                $this->commercialActionError =
                    'Usuário não encontrado.';

                return;
            }
        }

        try {
            $state =
                $service->assign(
                    company: $company,

                    owner: $owner,
                );

            $label =
                $state
                    ->assignedUser
                    ?->name
                ?? 'Sem responsável';

            $this->commercialActionMessage =
                'Responsável atualizado: '
                .$label
                .'.';
        } catch (Throwable $exception) {
            report(
                $exception
            );

            $this->commercialActionError =
                'Não foi possível atualizar o responsável.';
        }
    }

    public function claimLead(
        int $companyId,
        LeadOwnershipService $service,
    ): void {
        abort_unless(
            $this
                ->isCommercialManager(),
            403
        );

        $user =
            auth()->user();

        if (! $user instanceof User) {
            $this->commercialActionError =
                'Usuário autenticado não encontrado.';

            return;
        }

        $this->assignOwner(
            companyId: $companyId,

            userId: (string) $user->id,

            service: $service,
        );
    }

    private function operationalLeadQuery()
    {
        return Company::query()
            ->select(
                'companies.*'
            )
            ->join(
                'company_sdr_scores as sdr',
                'sdr.company_id',
                '=',
                'companies.id'
            )
            ->leftJoin(
                'company_hubspot_leads as work',
                'work.company_id',
                '=',
                'companies.id'
            )
            ->where(
                function ($query): void {
                    $query
                        ->where(
                            'sdr.is_eligible',
                            true
                        )
                        ->orWhereNotNull(
                            'work.hubspot_deal_id'
                        );
                }
            )
            ->when(
                ! $this->isCommercialManager(),
                function ($query): void {
                    $userId =
                        $this
                            ->authenticatedUserId();

                    if ($userId === null) {
                        $query->whereRaw(
                            '1 = 0'
                        );

                        return;
                    }

                    $query->whereHas(
                        'leadWorkState',
                        fn ($ownerQuery) => $ownerQuery->where(
                            'assigned_user_id',
                            $userId
                        )
                    );
                }
            );
    }

    #[Computed]
    public function operationalCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->count();
    }

    #[Computed]
    public function newCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                function ($query): void {
                    $query
                        ->where(
                            'work.work_status',
                            'new'
                        )
                        ->orWhereNull(
                            'work.id'
                        );
                }
            )
            ->count();
    }

    #[Computed]
    public function contactingCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'contacting'
            )
            ->count();
    }

    #[Computed]
    public function waitingCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'waiting'
            )
            ->count();
    }

    #[Computed]
    public function discardedCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'discarded'
            )
            ->count();
    }

    #[Computed]
    public function futureCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'future'
            )
            ->count();
    }

    #[Computed]
    public function refusedCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'refused'
            )
            ->count();
    }

    #[Computed]
    public function convertedCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'converted'
            )
            ->count();
    }

    #[Computed]
    public function dailyQueueCount(): int
    {
        $userId =
            $this
                ->authenticatedUserId();

        if ($userId === null) {
            return 0;
        }

        return $this
            ->operationalLeadQuery()
            ->whereHas(
                'leadWorkState',
                fn ($query) => $query->where(
                    'assigned_user_id',
                    $userId
                )
            )
            ->where(
                function ($query): void {
                    $query
                        ->where(
                            function ($waitingQuery): void {
                                $waitingQuery
                                    ->where(
                                        'work.work_status',
                                        'waiting'
                                    )
                                    ->whereNotNull(
                                        'work.last_task_due_at'
                                    )
                                    ->where(
                                        'work.last_task_due_at',
                                        '<',
                                        now()
                                            ->addDay()
                                            ->startOfDay()
                                    );
                            }
                        )
                        ->orWhere(
                            'work.work_status',
                            'contacting'
                        )
                        ->orWhere(
                            function ($futureQuery): void {
                                $futureQuery
                                    ->where(
                                        'work.work_status',
                                        'future'
                                    )
                                    ->whereNotNull(
                                        'work.last_task_due_at'
                                    )
                                    ->where(
                                        'work.last_task_due_at',
                                        '<',
                                        now()
                                            ->addDay()
                                            ->startOfDay()
                                    );
                            }
                        );
                }
            )
            ->count();
    }

    public function applyDailyView(): void
    {
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;

        if (
            $this->dailyView
            === 'today'
        ) {
            $this->dailyView = '';

            $this->resetPage();

            return;
        }

        $this->dailyView =
            'today';

        $this->owner = '';
        $this->workStatus = '';
        $this->followUp = '';

        $this->resetPage();
    }

    #[Computed]
    public function overdueCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'waiting'
            )
            ->whereNotNull(
                'work.last_task_due_at'
            )
            ->where(
                'work.last_task_due_at',
                '<',
                now()
            )
            ->count();
    }

    #[Computed]
    public function dueTodayCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'waiting'
            )
            ->whereNotNull(
                'work.last_task_due_at'
            )
            ->where(
                'work.last_task_due_at',
                '>=',
                now()
            )
            ->where(
                'work.last_task_due_at',
                '<',
                now()
                    ->addDay()
                    ->startOfDay()
            )
            ->count();
    }

    #[Computed]
    public function upcomingCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'waiting'
            )
            ->whereNotNull(
                'work.last_task_due_at'
            )
            ->where(
                'work.last_task_due_at',
                '>=',
                now()
                    ->addDay()
                    ->startOfDay()
            )
            ->count();
    }

    #[Computed]
    public function unscheduledCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'waiting'
            )
            ->whereNull(
                'work.last_task_due_at'
            )
            ->count();
    }

    #[Computed]
    public function reprospectingReadyCount(): int
    {
        $cooldownDays =
            max(
                1,
                (int) config(
                    'prospector.crm.reprospecting_after_days',
                    180
                )
            );

        return $this
            ->operationalLeadQuery()
            ->where(
                function ($query) use (
                    $cooldownDays
                ): void {
                    $query
                        ->where(
                            function ($futureQuery): void {
                                $futureQuery
                                    ->where(
                                        'work.work_status',
                                        'future'
                                    )
                                    ->whereNotNull(
                                        'work.last_task_due_at'
                                    )
                                    ->where(
                                        'work.last_task_due_at',
                                        '<=',
                                        now()
                                    );
                            }
                        )
                        ->orWhere(
                            function ($refusedQuery) use (
                                $cooldownDays
                            ): void {
                                $refusedQuery
                                    ->where(
                                        'work.work_status',
                                        'refused'
                                    )
                                    ->whereNotNull(
                                        'work.work_status_changed_at'
                                    )
                                    ->where(
                                        'work.work_status_changed_at',
                                        '<=',
                                        now()->subDays(
                                            $cooldownDays
                                        )
                                    );
                            }
                        );
                }
            )
            ->count();
    }

    public function applyReprospectingReadyView(): void
    {
        $enable =
            ! $this->reprospectingReadyOnly;

        $this->dailyView = '';
        $this->followUp = '';
        $this->workStatus = '';
        $this->staleOnly = false;

        $this->reprospectingReadyOnly =
            $enable;

        $this->resetPage();
    }

    /**
     * @return array{
     *     applicable: bool,
     *     eligible: bool,
     *     reason: string,
     *     message: string,
     *     next_allowed_at: string|null,
     *     days_remaining: int|null
     * }|null
     */
    public function reprospectingInfo(
        ?CompanyHubSpotLead $lead
    ): ?array {
        if ($lead === null) {
            return null;
        }

        $result =
            app(
                HubSpotLeadReprospectingService::class
            )->evaluate(
                $lead
            );

        return $result['applicable']
            ? $result
            : null;
    }

    public function staleAfterDays(): int
    {
        return max(
            1,
            (int) config(
                'prospector.sdr.stale_after_days',
                7
            )
        );
    }

    #[Computed]
    public function staleCount(): int
    {
        return $this
            ->operationalLeadQuery()
            ->where(
                'work.work_status',
                'contacting'
            )
            ->whereNotNull(
                'work.last_activity_at'
            )
            ->where(
                'work.last_activity_at',
                '<=',
                now()->subDays(
                    $this->staleAfterDays()
                )
            )
            ->count();
    }

    public function applyStaleView(): void
    {
        $enable =
            ! $this->staleOnly;

        $this->dailyView = '';
        $this->followUp = '';
        $this->workStatus = '';
        $this->reprospectingReadyOnly = false;

        $this->staleOnly =
            $enable;

        $this->resetPage();
    }

    /**
     * Cartões de vencimento: usam a MESMA consulta HubSpot de v242DueCounts.
     * Os campos legados workStatus/followUp são preservados para links antigos,
     * mas não filtram por work.last_task_due_at quando o card está ativo.
     */
    public function applyFigmaFollowUp(string $period): void
    {
        abort_unless(in_array($period, ['overdue', 'today'], true), 422);
        $this->clearFilters();
        $this->applyFollowUpView($period);
        $this->dueActionOnly = true;
        $this->queueDuePeriod = $period;
        $this->resetPage();
        $this->resetPage('dueTaskPage');
    }

    /** Card Sem responsável deve ser um filtro novo, não misturar com Atrasados. */
    public function applyFigmaUnassigned(): void
    {
        abort_unless($this->isCommercialManager(), 403);
        $this->clearFilters();
        $this->owner = 'unassigned';
        $this->resetPage();
    }

    /** @param Builder<Company> $query */
    private function applyV42DueQueue(Builder $query): void
    {
        $service = app(LeadCrmSituationService::class);
        if ($this->queueDuePeriod === 'overdue') {
            $service->dueForAuthenticatedUserPeriod($query, null, now());

            return;
        }
        if ($this->queueDuePeriod === 'today') {
            $service->dueForAuthenticatedUserPeriod($query, now(), today()->addDay());

            return;
        }
        $service->dueForAuthenticatedUser($query);
    }

    public function applyFollowUpView(
        string $view
    ): void {
        $this->dailyView = '';
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;

        $this->followUp =
            in_array(
                $view,
                [
                    'overdue',
                    'today',
                    'upcoming',
                    'unscheduled',
                ],
                true
            )
                ? $view
                : '';

        if (
            $this->followUp
            !== ''
        ) {
            $this->workStatus =
                'waiting';
        }

        $this->resetPage();
    }

    public function applyQuickView(
        string $view
    ): void {
        $this->dailyView = '';
        $this->staleOnly = false;
        $this->reprospectingReadyOnly = false;

        $this->workStatus =
            in_array(
                $view,
                [
                    'new',
                    'contacting',
                    'waiting',
                    'future',
                    'refused',
                    'converted',
                    'discarded',
                ],
                true
            )
                ? $view
                : '';

        $this->followUp = '';

        $this->resetPage();
    }

    public function applyKpiView(
        string $view
    ): void {
        /*
         * O número exibido nos KPIs representa
         * a fila operacional completa.
         *
         * Ao clicar no card limpamos filtros
         * anteriores para que a lista corresponda
         * exatamente ao número apresentado.
         */
        $this->clearFilters();

        if ($view === 'high') {
            $this->priority = 'high';

            $this->resetPage();

            return;
        }

        if (
            in_array(
                $view,
                [
                    'new',
                    'contacting',
                    'waiting',
                    'future',
                ],
                true
            )
        ) {
            $this->workStatus =
                $view;
        }

        $this->resetPage();
    }

    /**
     * Etapas gerais pertencem a TODOS os negocios, independentemente de CNPJ.
     * Vendedores nao podem abrir esta consulta por Livewire, mesmo manipulando requests.
     */
    public function applyGlobalHubSpotStageView(int $index): void
    {
        abort_unless($this->isCommercialManager(), 403);

        $stage = $this->globalHubSpotStageOptions[$index]['label'] ?? null;
        abort_unless(is_string($stage) && trim($stage) !== '', 422);
        $stage = trim($stage);

        $this->clearFilters();
        $this->globalHubSpotStage = $stage;
        // Continua filtrando tambem empresas com vinculo fiscal e CRM sem CNPJ.
        $this->crm = 'stage:'.$stage;
        $this->resetPage('globalStageDealsPage');
    }

    public function clearGlobalHubSpotStageView(): void
    {
        abort_unless($this->isCommercialManager(), 403);
        $this->globalHubSpotStage = '';
        $this->selectedGlobalDealIds = [];
        $this->selectedLeadIds = [];
        $this->crm = '';
        $this->resetPage();
        $this->resetPage('hubspotPage');
        $this->resetPage('globalStageDealsPage');
    }

    /**
     * Resultados do filtro GLOBAL incluem Deals sem associacao a Company.
     * Contagens e resultados seguem as mesmas regras de stage_label/stage_id.
     *
     * @return LengthAwarePaginator
     */
    /** @return Builder<HubSpotDeal> */
    private function globalHubSpotStageQuery(): Builder
    {
        $stage = trim($this->globalHubSpotStage);
        $query = HubSpotDeal::query();

        if (! $this->isCommercialManager() || $stage === '') {
            return $query->whereRaw('1 = 0');
        }

        $allowed = collect($this->globalHubSpotStageOptions)
            ->contains(static fn (array $row): bool => (string) ($row['label'] ?? '') === $stage);
        if (! $allowed) {
            return $query->whereRaw('1 = 0');
        }

        $stageIds = HubSpotPipelineStage::query()
            ->where('stage_label', $stage)
            ->whereNotNull('stage_id')
            ->pluck('stage_id')->all();

        return $query->where(static function ($match) use ($stage, $stageIds): void {
            $match->where('hubspot_deals.stage_label', $stage);
            if ($stageIds !== []) {
                $match->orWhereIn('hubspot_deals.stage_id', $stageIds);
            }
        });
    }

    /** @return LengthAwarePaginator */
    #[Computed]
    public function globalHubSpotStageDeals()
    {
        return $this->globalHubSpotStageQuery()
            ->with(['companies.prospectorCompany', 'stage'])
            ->orderByDesc('hubspot_deals.id')
            ->paginate(15, ['*'], 'globalStageDealsPage');
    }

    /**
     * Mesmo escopo do contador "Pipeline HubSpot - Minha carteira".
     * Nunca aceita Deal por stage_label sem antes confirmar vínculo fiscal
     * confiável e atribuição da Company ao usuário autenticado.
     *
     * @return Builder<HubSpotDeal>
     */
    private function personalHubSpotStageQuery(): Builder
    {
        $query = HubSpotDeal::query();
        $userId = $this->effectivePipelineOwnerId();
        $stage = trim($this->personalHubSpotStage);
        if ($userId === null || $stage === '') {
            return $query->whereRaw('1 = 0');
        }

        $isSelectable = collect($this->crmStageOptions)
            ->contains(static fn (array $option): bool => (string) ($option['label'] ?? '') === $stage);
        if (! $isSelectable) {
            return $query->whereRaw('1 = 0');
        }

        // Consulta idêntica à base fiscal do crmStageOptions() da V40.
        $ownedCompanyIds = CompanyLeadWorkState::query()
            ->select('company_id')
            ->where('assigned_user_id', $userId);
        $query->whereHas('commercialCompanies', static function ($hubspot) use ($ownedCompanyIds): void {
            $hubspot->trustedFiscalLink()
                ->whereIn('hubspot_companies.company_id', $ownedCompanyIds);
        });

        // Um label salvo antes da reconciliação não pode ocultar o estágio.
        $stageIds = HubSpotPipelineStage::query()
            ->where('stage_label', $stage)
            ->whereNotNull('stage_id')
            ->pluck('stage_id')
            ->all();

        return $query->where(static function ($matching) use ($stage, $stageIds): void {
            $matching->where('hubspot_deals.stage_label', $stage);
            if ($stageIds !== []) {
                $matching->orWhereIn('hubspot_deals.stage_id', $stageIds);
            }
        });
    }

    /** @return LengthAwarePaginator */
    #[Computed]
    public function personalHubSpotStageDeals()
    {
        return $this->personalHubSpotStageQuery()
            ->with(['companies.prospectorCompany', 'stage'])
            ->orderByDesc('hubspot_deals.id')
            ->paginate(15, ['*'], 'globalStageDealsPage');
    }

    public function clearPersonalHubSpotStageView(): void
    {
        $this->personalHubSpotStage = '';
        $this->crm = '';
        $this->selectedGlobalDealIds = [];
        $this->selectedLeadIds = [];
        $this->resetPage();
        $this->resetPage('globalStageDealsPage');
    }

    public function applyCrmStageView(
        int $index
    ): void {
        $options =
            $this->crmStageOptions;

        $stage =
            $options[
                $index
            ]['label']
            ?? null;

        if (
            ! is_string($stage)
            || trim($stage) === ''
        ) {
            return;
        }

        $stage =
            trim(
                $stage
            );

        /*
         * A contagem das etapas é global.
         * Limpamos filtros anteriores para que
         * clicar numa etapa mostre sua base real.
         */
        // Preserva a pessoa selecionada antes de limpar os demais filtros.
        $ownerChoice = $this->owner;
        $this->clearFilters();
        $this->personalHubSpotStage = $stage;

        $this->owner = $this->isCommercialManager()
            && ctype_digit($ownerChoice) && (int) $ownerChoice > 0
            ? $ownerChoice : 'mine';
        $this->crm =
            'stage:'
            .$stage;

        $this->resetPage();
        $this->resetPage('globalStageDealsPage');
    }

    public function summaryPercent(
        int $count
    ): string {
        $total =
            $this->operationalCount;

        if ($total <= 0) {
            return '0%';
        }

        return number_format(
            (
                $count
                / $total
            )
            * 100,
            1,
            ',',
            '.'
        )
            .'%';
    }

    public function resumeLead(
        int $leadId,
        HubSpotLeadReprospectingActionService $service,
    ): void {
        $this->commercialActionMessage = '';
        $this->commercialActionError = '';

        $lead =
            CompanyHubSpotLead::query()
                ->findOrFail(
                    $leadId
                );

        $this->assertCanOperateLead(
            $lead
        );

        try {
            $updated =
                $service->resume(
                    $lead
                );

            $this->commercialActionMessage =
                'Lead retomado no HubSpot. Status atual: '
                .$this->workStatusLabel(
                    $updated->work_status
                )
                .'.';
        } catch (DomainException $exception) {
            $this->commercialActionError =
                $exception->getMessage();
        } catch (Throwable $exception) {
            report(
                $exception
            );

            $this->commercialActionError =
                'Não foi possível retomar o lead no HubSpot.';
        }
    }

    public function crmLabel(
        ?string $status
    ): string {
        return match ($status) {
            'client' => 'Cliente',

            'opportunity' => 'Oportunidade',

            'prospected' => 'Reprospecção',

            'known' => 'Conhecido',

            'not_found' => 'Não encontrado',

            default => 'Não verificado',
        };
    }

    public function scoreQualityLabel(
        int $score
    ): string {
        return match (true) {
            $score >= 85 => 'Excelente',

            $score >= 70 => 'Muito bom',

            $score >= 50 => 'Bom',

            default => 'Baixo',
        };
    }

    public function scoreQualityClass(
        int $score
    ): string {
        return $score >= 50
            ? 'is-good'
            : 'is-low';
    }

    /**
     * Todos os negócios encontrados para
     * a empresa no HubSpot.
     *
     * Negócios abertos aparecem primeiro,
     * depois ganhos e por último os demais
     * negócios encerrados.
     *
     * @return list<array{
     *     id: string,
     *     name: string,
     *     stage: string,
     *     state: string,
     *     url: string|null
     * }>
     */
    public function crmDeals(
        ?CompanyCrmCheck $crm
    ): array {
        if ($crm === null) {
            return [];
        }

        $rawDeals =
            data_get(
                $crm->metadata ?? [],
                'deals',
                []
            );

        if (! is_array($rawDeals)) {
            return [];
        }

        $deals = [];

        foreach ($rawDeals as $deal) {
            if (! is_array($deal)) {
                continue;
            }

            $rawId =
                $deal['id']
                ?? null;

            $id =
                is_scalar($rawId)
                    ? trim(
                        (string) $rawId
                    )
                    : '';

            $rawStage =
                $deal['stage_label']
                ?? $deal['stage_id']
                ?? null;

            $stage =
                is_scalar($rawStage)
                    ? trim(
                        (string) $rawStage
                    )
                    : '';

            if ($stage === '') {
                $stage =
                    'Sem etapa';
            }

            $rawName =
                $deal['name']
                ?? null;

            $name =
                is_scalar($rawName)
                    ? trim(
                        (string) $rawName
                    )
                    : '';

            if ($name === '') {
                $name =
                    'Negócio HubSpot';
            }

            $isWon =
                (bool) (
                    $deal['is_closed_won']
                    ?? false
                );

            $isClosed =
                (bool) (
                    $deal['is_closed']
                    ?? false
                );

            $state =
                $isWon
                    ? 'won'
                    : (
                        $isClosed
                            ? 'closed'
                            : 'active'
                    );

            $deals[] = [
                'id' => $id,

                'name' => $name,

                'stage' => $stage,

                'state' => $state,

                'url' => $id !== ''
                        ? $this
                            ->hubSpotDealUrlById(
                                $id
                            )
                        : null,
            ];
        }

        $rank = [
            'active' => 0,
            'won' => 1,
            'closed' => 2,
        ];

        usort(
            $deals,
            static function (
                array $a,
                array $b
            ) use (
                $rank
            ): int {
                $aRank =
                    $rank[
                        $a['state']
                    ]
                    ?? 99;

                $bRank =
                    $rank[
                        $b['state']
                    ]
                    ?? 99;

                if ($aRank !== $bRank) {
                    return $aRank
                        <=>
                        $bRank;
                }

                return strcasecmp(
                    $a['stage'],
                    $b['stage']
                );
            }
        );

        return $deals;
    }

    public function hubSpotDealUrlById(
        string $dealId
    ): ?string {
        $dealId =
            trim(
                $dealId
            );

        $portalId =
            trim(
                (string) config(
                    'services.hubspot.portal_id'
                )
            );

        if (
            $dealId === ''
            || $portalId === ''
        ) {
            return null;
        }

        return sprintf(
            'https://app.hubspot.com/contacts/%s/record/0-3/%s',
            rawurlencode(
                $portalId
            ),
            rawurlencode(
                $dealId
            ),
        );
    }

    public function priorityLabel(
        ?string $priority
    ): string {
        return match ($priority) {
            'very_high' => 'Muito alta',

            'high' => 'Alta',

            'medium' => 'Média',

            default => 'Baixa',
        };
    }

    public function hubSpotCompanyUrlById(
        ?string $companyId
    ): ?string {
        $companyId =
            trim(
                (string) $companyId
            );

        $portalId =
            trim(
                (string) config(
                    'services.hubspot.portal_id'
                )
            );

        if (
            $portalId === ''
            || $companyId === ''
        ) {
            return null;
        }

        return sprintf(
            'https://app.hubspot.com/contacts/%s/record/0-2/%s',
            rawurlencode(
                $portalId
            ),
            rawurlencode(
                $companyId
            ),
        );
    }

    public function hubSpotCompanyUrl(
        ?CompanyCrmCheck $crm
    ): ?string {
        if ($crm === null) {
            return null;
        }

        $portalId =
            trim(
                (string) config(
                    'services.hubspot.portal_id'
                )
            );

        $companyId =
            trim(
                (string) $crm
                    ->external_id
            );

        if (
            $portalId !== ''
            && $companyId !== ''
        ) {
            return sprintf(
                'https://app.hubspot.com/contacts/%s/record/0-2/%s',
                rawurlencode(
                    $portalId
                ),
                rawurlencode(
                    $companyId
                ),
            );
        }

        $externalUrl =
            trim(
                (string) $crm
                    ->external_url
            );

        if (
            $externalUrl !== ''
            && filter_var(
                $externalUrl,
                FILTER_VALIDATE_URL
            ) !== false
        ) {
            return $externalUrl;
        }

        return null;
    }

    public function hubSpotDealUrl(
        ?CompanyHubSpotLead $lead
    ): ?string {
        if ($lead === null) {
            return null;
        }

        $portalId =
            trim(
                (string) config(
                    'services.hubspot.portal_id'
                )
            );

        $dealId =
            trim(
                (string) $lead
                    ->hubspot_deal_id
            );

        if (
            $portalId === ''
            || $dealId === ''
        ) {
            return null;
        }

        return sprintf(
            'https://app.hubspot.com/contacts/%s/record/0-3/%s',
            rawurlencode(
                $portalId
            ),
            rawurlencode(
                $dealId
            ),
        );
    }

    public function nextTaskSubject(
        ?CompanyHubSpotLead $lead
    ): ?string {
        if ($lead === null) {
            return null;
        }

        $tasks =
            data_get(
                $lead->metadata ?? [],
                'hubspot_status.open_tasks',
                []
            );

        if (! is_array($tasks)) {
            return null;
        }

        $validTasks = [];

        foreach ($tasks as $task) {
            if (! is_array($task)) {
                continue;
            }

            $subject =
                trim(
                    (string) (
                        $task['subject']
                        ?? ''
                    )
                );

            if ($subject === '') {
                continue;
            }

            $validTasks[] = [
                'subject' => $subject,

                'due_at' => is_string(
                    $task['due_at']
                    ?? null
                )
                        ? $task['due_at']
                        : null,
            ];
        }

        if ($validTasks === []) {
            return null;
        }

        usort(
            $validTasks,
            static function (
                array $a,
                array $b
            ): int {
                $aDue =
                    $a['due_at']
                    ?? '9999';

                $bDue =
                    $b['due_at']
                    ?? '9999';

                return strcmp(
                    $aDue,
                    $bDue
                );
            }
        );

        return $validTasks[0][
            'subject'
        ];
    }

    public function workContext(
        ?CompanyHubSpotLead $lead
    ): string {
        if ($lead === null) {
            return 'Ainda não enviado ao HubSpot';
        }

        if (
            $lead->work_status
            === 'waiting'
        ) {
            return $this->nextTaskSubject(
                $lead
            )
                ?? 'Follow-up pendente';
        }

        if (
            $lead->work_status
            === 'contacting'
        ) {
            if (
                $lead->last_activity_at
                !== null
            ) {
                return 'Último contato em '
                    .$lead
                        ->last_activity_at
                        ->format(
                            'd/m/Y H:i'
                        );
            }

            return 'Abordagem em andamento';
        }

        return match (
            $lead->work_status
        ) {
            'future' => 'Último contato há mais de 30 dias',

            'reprospecting' => 'Sem atividade comercial há mais de 90 dias',

            'refused' => 'Negócio marcado como recusado no HubSpot',

            'converted' => 'Negócio fechado no HubSpot',

            'discarded' => 'Negócio descartado no HubSpot',

            default => 'Ainda não houve contato',
        };
    }

    public function workContextClass(
        ?CompanyHubSpotLead $lead
    ): string {
        if ($lead === null) {
            return 'text-[var(--ec-text-muted)]';
        }

        if (
            $lead->work_status
                === 'waiting'
            && $lead->last_task_due_at
                ?->isPast()
        ) {
            return 'text-red-300';
        }

        return match (
            $lead->work_status
        ) {
            'waiting' => 'text-amber-300',

            'contacting' => 'text-[var(--ec-text-soft)]',

            'future' => 'text-violet-300',

            'reprospecting' => 'text-rose-300',

            'refused' => 'text-rose-300',

            'converted' => 'text-emerald-300',

            'discarded' => 'text-[var(--ec-text-muted)]',

            default => 'text-[var(--ec-text-muted)]',
        };
    }

    public function nextActionLabel(
        ?CompanyHubSpotLead $lead
    ): string {
        if ($lead === null) {
            return 'Iniciar abordagem';
        }

        return match (
            $lead->work_status
        ) {
            'waiting' => $lead->last_task_due_at
                ?->isPast()
                    ? 'Retomar atrasado'
                    : 'Abrir follow-up',

            'contacting' => 'Continuar abordagem',

            'future' => 'Ver oportunidade futura',

            'reprospecting' => 'Retomar contato',

            'refused' => 'Ver recusa',

            'converted' => 'Ver negócio ganho',

            'discarded' => 'Ver histórico',

            default => 'Iniciar abordagem',
        };
    }

    public function nextActionClass(
        ?CompanyHubSpotLead $lead
    ): string {
        if ($lead === null) {
            return 'text-emerald-300 hover:text-emerald-200';
        }

        if (
            $lead->work_status
            === 'waiting'
            && $lead->last_task_due_at
                ?->isPast()
        ) {
            return 'text-red-300 hover:text-red-200';
        }

        return match (
            $lead->work_status
        ) {
            'waiting' => 'text-amber-300 hover:text-amber-200',

            'contacting' => 'text-cyan-300 hover:text-cyan-200',

            'future' => 'text-violet-300 hover:text-violet-200',

            'reprospecting' => 'text-rose-300 hover:text-rose-200',

            'refused' => 'text-rose-300 hover:text-rose-200',

            'converted' => 'text-emerald-300 hover:text-emerald-200',

            'discarded' => 'text-[var(--ec-text-muted)] hover:text-[var(--ec-text)]',

            default => 'text-emerald-300 hover:text-emerald-200',
        };
    }

    public function exportLabel(
        ?CompanyExportIntelligence $export
    ): string {
        if ($export === null) {
            return 'Não pesquisada';
        }

        if (
            $export->research_status
            !== 'completed'
        ) {
            return match (
                $export->research_status
            ) {
                'queued' => 'Na fila',

                'processing' => 'Pesquisando',

                'failed' => 'Pesquisa falhou',

                default => 'Não pesquisada',
            };
        }

        if (
            $export->direct_status === 'yes'
            || $export->indirect_status === 'yes'
            || $export->trading_status === 'yes'
        ) {
            return 'Atuação identificada';
        }

        return 'Não comprovada';
    }

    /**
     * @return list<array{
     *     label: string,
     *     detail: string,
     *     points: int
     * }>
     */
    public function scoreReasons(
        ?CompanySdrScore $score
    ): array {
        $factors =
            $score
                ?->factors;

        if (! is_array($factors)) {
            return [];
        }

        $reasons = [];

        foreach ($factors as $factor) {
            if (! is_array($factor)) {
                continue;
            }

            $points =
                is_numeric(
                    $factor[
                        'points'
                    ]
                    ?? null
                )
                    ? (int) $factor[
                        'points'
                    ]
                    : 0;

            if ($points <= 0) {
                continue;
            }

            $label =
                trim(
                    (string) (
                        $factor[
                            'label'
                        ]
                        ?? ''
                    )
                );

            if ($label === '') {
                continue;
            }

            $reasons[] = [
                'label' => $label,

                'detail' => trim(
                    (string) (
                        $factor[
                            'detail'
                        ]
                        ?? ''
                    )
                ),

                'points' => $points,
            ];
        }

        usort(
            $reasons,
            static fn (
                array $a,
                array $b
            ): int => $b[
                    'points'
                ]
                <=>
                $a[
                    'points'
                ]
        );

        return array_slice(
            $reasons,
            0,
            3
        );
    }
};
?>

{{-- LEADS_POLL_SINGLE_V249: uma atualizacao a cada 30s evita duas renderizacoes caras a cada 10s.
     Atualizacao mais frequente do status deve usar um componente isolado, nao o workspace inteiro. --}}
<div
    data-ec-redesign="leads"
    class="ec-page-shell leads-rf leads-v11 leads-v13 leads-v15 leads-v16 leads-v18 leads-v19 leads-v20 leads-v23 lf34-leads lf36-leads"
    wire:poll.30s="$refresh"
>


<div class="rf-shell">

    <header class="rf-header">

        <div>

            <div class="rf-kicker">
                    @if (!$this->isCommercialManager() || $owner === 'mine')
                        Sua fila comercial
                    @else
                        Leads
                    @endif
                </div>

            <div class="rf-title-row">

                <h1 class="rf-title">
                    @if ($hubSpotOnly)
                        CRM sem identidade fiscal confirmada
                    @elseif ($crmSituation === 'new')
                        Novos para prospectar
                    @elseif ($dueActionOnly || in_array($followUp, ['overdue', 'today'], true))
                        Sua fila comercial
                    @elseif ($owner === 'mine' || ! $this->isCommercialManager())
                        Minha fila comercial
                    @else
                        Sua fila comercial
                    @endif
                </h1>

                <span class="rf-count-pill">
                    {{
                        number_format(
                            $this->operationalCount,
                            0,
                            ',',
                            '.'
                        )
                    }}
                </span>

            </div>

            <p class="rf-subtitle">
                    @if ($hubSpotOnly)
                        Confira os registros antes de relacioná-los à base empresarial.
                    @elseif ($crmSituation === 'new')
                        Empresas com situação CRM Novo no recorte autorizado.
                    @elseif ($dueActionOnly || in_array($followUp, ['overdue', 'today'], true))
                        Priorize os retornos vencidos ou previstos para hoje.
                    @elseif ($owner === 'mine' || ! $this->isCommercialManager())
                        Acompanhe sua carteira e as próximas ações comerciais.
                    @else
                        Escolha a próxima empresa para trabalhar com contexto e prioridade.
                    @endif
                </p>

        </div>



        <div class="rf-header-actions">
            @if ($this->isCommercialManager())
                <a class="lf34-header-link" href="{{ route('leads.index', ['hubSpotOnly' => 1]) }}" wire:navigate>CRM sem CNPJ</a>
            @endif

    @php
        $hubSpotHealth =
            $this
                ->hubSpotRealtimeHealth;
    @endphp

    <details class="lv14-hubspot-status"
                x-on:click.outside="$el.removeAttribute('open')"
                x-on:keydown.escape="$el.removeAttribute('open')">
                <summary class="lv14-hubspot-summary" title="Clique para consultar a saúde da integração">
                    <span class="lv14-hubspot-dot is-{{ $hubSpotHealth['status'] }}" aria-hidden="true"></span>
                    <span class="lv14-hubspot-copy">
                        <strong>{{ $hubSpotHealth['status'] === 'healthy' && $hubSpotHealth['tunnel_checked'] ? 'HubSpot sincronizado' : $hubSpotHealth['label'] }}</strong>
                        <small>Último webhook {{ $hubSpotHealth['last_event_label'] }}</small>
                    </span>
                    <span class="lv14-hubspot-chevron" aria-hidden="true">⌄</span>
                </summary>
                <div class="lv14-hubspot-popup" role="region" aria-label="Diagnósticos do HubSpot">
<section
        class="
            rf-hubspot-health
            is-{{ $hubSpotHealth['status'] }}
        "
        x-data="{ expanded: false }"
        x-bind:class="{ 'lv11-health-expanded': expanded }"
        tabindex="0"
    >

        <div class="rf-hubspot-health-content">

            <div class="rf-hubspot-health-main">

                <span class="rf-hubspot-health-dot"></span>

                <strong>
                    {{ $hubSpotHealth['label'] }}
                </strong>

                <span>
                    Último webhook
                    {{
                        $hubSpotHealth[
                            'last_event_label'
                        ]
                    }}
                </span>

                <span>·</span>

                <span>
                    {{
                        number_format(
                            $hubSpotHealth[
                                'pending'
                            ],
                            0,
                            ',',
                            '.'
                        )
                    }}
                    pendente(s)
                </span>

                @if (
                    $hubSpotHealth[
                        'failed_recently'
                    ] > 0
                )

                    <span>
                        ·
                        {{
                            $hubSpotHealth[
                                'failed_recently'
                            ]
                        }}
                        falha(s) na última hora
                    </span>

                @endif

            </div>


            <button type="button" class="lv11-health-more"
                    x-on:click="expanded = !expanded"
                    x-bind:aria-expanded="expanded ? 'true' : 'false'"
                    aria-controls="lv11-hubspot-diagnostics">Detalhes da integração</button>

            <div id="lv11-hubspot-diagnostics" class="rf-hubspot-health-checks">

                <span
                    class="
                        rf-hubspot-check
                        {{
                            $hubSpotHealth[
                                'webhook_worker_online'
                            ]
                                ? 'is-ok'
                                : 'is-bad'
                        }}
                    "
                >
                    <i></i>

                    Worker webhook

                    <strong>
                        {{
                            $hubSpotHealth[
                                'webhook_worker_label'
                            ]
                        }}
                    </strong>
                </span>


                <span
                    class="
                        rf-hubspot-check
                        {{
                            $hubSpotHealth[
                                'realtime_worker_online'
                            ]
                                ? 'is-ok'
                                : 'is-bad'
                        }}
                    "
                >
                    <i></i>

                    Worker realtime

                    <strong>
                        {{
                            $hubSpotHealth[
                                'realtime_worker_label'
                            ]
                        }}
                    </strong>
                </span>


                @if (
                    $hubSpotHealth[
                        'tunnel_checked'
                    ]
                )

                    <span
                        class="
                            rf-hubspot-check
                            {{
                                $hubSpotHealth[
                                    'tunnel_online'
                                ]
                                    ? 'is-ok'
                                    : 'is-bad'
                            }}
                        "
                    >
                        <i></i>

                        Webhook público

                        <strong>
                            {{
                                $hubSpotHealth[
                                    'tunnel_label'
                                ]
                            }}
                        </strong>
                    </span>

                @else

                    <span
                        class="
                            rf-hubspot-check
                            is-unknown
                        "
                    >
                        <i></i>

                        Webhook público

                        <strong>
                            {{
                                $hubSpotHealth[
                                    'tunnel_label'
                                ]
                            }}
                        </strong>
                    </span>

                @endif

            </div>

        </div>


        @if (
            in_array(
                $hubSpotHealth[
                    'status'
                ],
                [
                    'delayed',
                    'degraded',
                ],
                true
            )
        )

            <div class="rf-hubspot-health-warning">

                @if (
                    ! $hubSpotHealth[
                        'webhook_worker_online'
                    ]
                )
                    Fila de webhooks sem heartbeat.
                @elseif (
                    ! $hubSpotHealth[
                        'realtime_worker_online'
                    ]
                )
                    Fila realtime sem heartbeat.
                @elseif (
                    $hubSpotHealth[
                        'tunnel_checked'
                    ]
                    && ! $hubSpotHealth[
                        'tunnel_online'
                    ]
                )
                    URL pública do webhook não está respondendo corretamente.
                @elseif (
                    $hubSpotHealth[
                        'oldest_pending_label'
                    ]
                )
                    Evento mais antigo pendente
                    {{
                        $hubSpotHealth[
                            'oldest_pending_label'
                        ]
                    }}.
                @else
                    Existem falhas recentes na integração HubSpot.
                @endif

            </div>

        @endif


        @if (
            $hubSpotHealth[
                'bulk_active'
            ]
        )

            <div class="rf-hubspot-bulk">

                <div class="rf-hubspot-bulk-head">

                    <span>
                        Conferência geral
                    </span>

                    <strong>
                        {{
                            $hubSpotHealth[
                                'bulk_progress'
                            ]
                        }}%
                    </strong>

                    <span>
                        {{
                            $hubSpotHealth[
                                'bulk_label'
                            ]
                        }}
                    </span>

                </div>

                <div class="rf-hubspot-bulk-track">

                    <div
                        class="rf-hubspot-bulk-bar"
                        style="
                            width:
                            {{
                                $hubSpotHealth[
                                    'bulk_progress'
                                ]
                            }}%;
                        "
                    ></div>

                </div>

            </div>

        @endif

    </section>
                </div>
            </details>



            <button
                type="button"
                class="rf-export-button"
                wire:click="exportExcel"
                wire:loading.attr="disabled"
                wire:target="exportExcel"
            >
                <span
                    wire:loading.remove
                    wire:target="exportExcel"
                >
                    ↓ Exportar Excel
                </span>

                <span
                    wire:loading
                    wire:target="exportExcel"
                >
                    Gerando Excel...
                </span>
            </button>

        </div>

</header>





    @if (!$hubSpotOnly)
        @include('partials.leads-figma-tabs')

    @if ($commercialActionMessage !== '')

        <div
            class="rf-alert rf-alert-ok"
            role="status"
            aria-live="polite"
        >
            {{ $commercialActionMessage }}
        </div>

    @endif


    @if ($commercialActionError !== '')

        <div
            class="rf-alert rf-alert-error"
            role="alert"
            aria-live="assertive"
        >
            {{ $commercialActionError }}
        </div>

    @endif


    @include('partials.leads-summary-toolbar')

    <details class="lf36-extra-shortcuts">
        <summary>Outros atalhos de fila</summary>
        @include('partials.leads-summary-controls')
    </details>


        <section class="rf-panel rf-filters">

        <div class="rf-filters-head lf364-filter-header">
            <div class="lf364-filter-header-copy">
                <strong>Refinar fila</strong>
                <span class="lf364-filter-caption">Combine critérios para encontrar as próximas empresas.</span>
            </div>
            <div class="lf364-filter-header-actions">
                {{-- O Livewire controla a visibilidade; não aplicar display:...!important aqui. --}}
                <div class="lf364-filter-progress rf-filters-loading" style="display: none;" wire:loading.delay.longer
                     wire:target="search,priority,icp,crm,crmSituation,state,owner,workStatus,followUp"
                     role="status" aria-live="polite">Atualizando filtros...</div>
                <button type="button" wire:click="clearFilters"
                        class="rf-filters-clear lf364-filter-clear">Limpar filtros</button>
            </div>
        </div>

        <div class="rf-filter-main">

            <div class="lf36-filter-field">
    <label for="lf36-filter-search">Empresa ou CNPJ</label>
    <input id="lf36-filter-search"
                type="search"
                wire:model.live.debounce.350ms="search"
                class="rf-input"
                placeholder="Buscar empresa ou CNPJ..."
            >
</div>


            <div class="lf36-filter-field">
    <label for="lf36-filter-priority">Prioridade</label>
    <select id="lf36-filter-priority"
                wire:model.live="priority"
                class="rf-select"
            >
                <option value="">
                    Todas prioridades
                </option>

                <option value="high">
                    Prioridade alta
                </option>

                <option value="medium">
                    Prioridade média
                </option>

                <option value="low">
                    Prioridade baixa
                </option>
            </select>
</div>


            <div class="lf36-filter-field">
    <label for="lf36-filter-icp">ICP</label>
    <select id="lf36-filter-icp"
                wire:model.live="icp"
                class="rf-select"
            >
                <option value="">
                    Todos ICP
                </option>

                <option value="A">
                    ICP A
                </option>

                <option value="B">
                    ICP B
                </option>

                <option value="C">
                    ICP C
                </option>

                <option value="D">
                    ICP D
                </option>
            </select>
</div>


            <div class="lf36-filter-field">
    <label for="ec-tax-regime-filter">Regime tributário (Receita)</label>
    <select id="ec-tax-regime-filter" class="rf-select" wire:model.live="taxRegime">
        <option value="">Todos os regimes</option>
        <option value="nao_optante">Não optante (Simples/MEI)</option>
        <option value="simples">Simples Nacional</option>
        <option value="mei">MEI / SIMEI</option>
        <option value="desconhecido">Não informado</option>
    </select>
</div>

            <div class="lf36-filter-field">
    <label for="lf36-filter-crmSituation">Situação CRM</label>
    <select id="lf36-filter-crmSituation" wire:model.live="crmSituation" class="rf-select lv15-crm-filter"
                    aria-label="Situação CRM">
                <option value="">Situação CRM — Todas</option>
                <option value="new">Novo — sem presença no HubSpot</option>
                <option value="known">Conhecido — movimentação até 30 dias</option>
                <option value="client">Cliente — cadastro interno ou negócio ganho</option>
                <option value="reprospecting">Reprospecção — sem contato há 90 dias</option>
                <option value="waiting">Aguardando retorno — tarefa pendente</option>
            </select>
</div>




        </div>


        <div class="rf-filter-secondary">




            @if (
                $this->isCommercialManager()
            )

                <div class="lf36-filter-field">
    <label for="lf36-filter-owner">Responsável</label>
    <select id="lf36-filter-owner"
                    wire:model.live="owner"
                    class="rf-select"
                >
                    <option value="">
                        Todos responsáveis
                    </option>

                    <option value="mine">
                        Meus leads
                    </option>

                    <option value="unassigned">
                        Sem responsável
                    </option>

                    @foreach (
                        $this->salesUsers
                        as $salesUser
                    )

                        <option
                            value="{{ $salesUser->id }}"
                        >
                            {{ $salesUser->name }}
                        </option>

                    @endforeach

                </select>
</div>

            @else
                <div class="lf36-readonly-owner">
                    <span>Responsável</span>
                    <strong>Minha carteira</strong>
                </div>
            @endif


            <div class="lf36-filter-field">
    <label for="lf36-filter-state">Estado</label>
    <select id="lf36-filter-state"
                wire:model.live="state"
                class="rf-select"
            >
                <option value="">
                    Todos estados
                </option>

                @foreach (
                    $this->states
                    as $stateOption
                )

                    <option
                        value="{{ $stateOption }}"
                    >
                        {{ $stateOption }}
                    </option>

                @endforeach
            </select>
</div>


            @if (
                $this->isCommercialManager()
            )

                <button
                    type="button"
                    wire:click="applyHubSpotOnlyView"
                    class="
                        rf-filter-action
                        {{
                            $hubSpotOnly
                                ? 'is-active'
                                : ''
                        }}
                    "
                >
                    CRM sem CNPJ
                    ·
                    {{
                        number_format(
                            $this->hubSpotOnlyOpenCount,
                            0,
                            ',',
                            '.'
                        )
                    }}
                </button>

            @endif


                                </div>
    @if ($crmSituation !== '' || $dueActionOnly)
        <div class="lv15-selected-filter" role="status">
            <span>
                @if ($dueActionOnly)
                    {{ match ($queueDuePeriod) {
                        'overdue' => 'Tarefas abertas com horário já vencido (inclusive hoje)',
                        'today' => 'Tarefas abertas que ainda vencem hoje',
                        default => 'Tarefas abertas vencidas ou previstas até o fim de hoje',
                    } }}
                @else
                    Situação CRM:
                    {{ match ($crmSituation) {
                        'new' => 'Novo',
                        'known' => 'Conhecido',
                        'client' => 'Cliente',
                        'reprospecting' => 'Reprospecção',
                        'waiting' => 'Aguardando retorno',
                        default => 'Todos',
                    } }}
                @endif
            </span>
            <button type="button" wire:click="clearFilters">Limpar filtro</button>
        </div>
    @endif


    </section>

    @if ($this->isCommercialManager())
            @include('partials.leads-figma-stages')
        @endif

        {{-- Faixa original preservada: evita perda de filtros e usa crmStageOptions. --}}
        <details class="lf361-pipeline-access" aria-label="Pipeline de negócios do responsável selecionado">
            <summary class="lf361-pipeline-summary">
                <span class="lf37-personal-title">Pipeline HubSpot · {{ $this->isCommercialManager() && ctype_digit($owner) ? ($this->salesUsers->firstWhere('id', (int) $owner)?->name ?? 'Responsável selecionado') : 'Minha carteira' }}</span>
                <span class="lf361-pipeline-open-label lf37-personal-meta">{{ collect($this->crmStageOptions)->sum('count') }} negócio(s) · Ver etapas</span>
            </summary>
            @include('partials.leads-crm-stage-strip')
        </details>
    @endif {{-- fim da interface da fila com CNPJ --}}




@if ($hubSpotOnly)
        @include('partials.leads-figma-crm')
    @endif


    @if (! $hubSpotOnly) {{-- EC_V42: tabela sempre visível mesmo com zero leads --}}

    @if ($dashboardView !== '' || $dashboardStage !== '' || $dashboardCompany !== '')
        <section class="rf-dashboard-drilldown" aria-label="Filtro aplicado pelo dashboard">
            <span>Visualização do dashboard:</span>
            <strong>
                @if ($dashboardCompany !== '')
                    Empresa selecionada
                @elseif ($dashboardStage !== '')
                    Meus negócios · {{ $dashboardStage === '__others__' ? 'Outras etapas' : $dashboardStage }}
                @elseif ($dashboardView === 'with_deal')
                    Leads com negócio HubSpot
                @elseif ($owner === 'unassigned')
                    Leads em operação sem responsável
                @else
                    Leads em operação
                @endif
            </strong>
            <button type="button" wire:click="clearFilters">Limpar filtros</button>
        </section>
    @endif

    <section class="rf-panel rf-list-panel" x-data="{ selectedIds: $wire.entangle('selectedLeadIds').live, stageSelectedIds: $wire.entangle('selectedGlobalDealIds').live, dueSelectedIds: $wire.entangle('selectedDueTaskIds').live }">

        <div class="rf-list-toolbar lf364-list-toolbar" data-testid="leads-list-toolbar">
            <div class="lf364-list-heading">
                <h2 class="lf36-list-title">Empresas para trabalhar</h2>
                <span class="lf364-list-hint">{{ $dueActionOnly ? 'Tarefas individuais atribuídas a você no HubSpot' : 'Sua fila de prospecção e acompanhamento' }}</span>
                @if ($globalHubSpotStage !== '')
                    {{-- EC_PROSPECTOR_V47: filtro ativo no cabeçalho usual da fila. --}}
                    <button type="button" class="lf47-active-stage-chip" wire:click="clearGlobalHubSpotStageView"
                            title="Remover filtro da etapa do HubSpot" aria-label="Limpar etapa selecionada">
                        <span>Negócios do HubSpot · {{ $globalHubSpotStage }}</span>
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.9"
                             stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                        <span class="sr-only">Limpar etapa</span>
                    </button>
                @endif

                @if ($personalHubSpotStage !== '')
                    <button type="button" class="lf47-active-stage-chip lf48-personal-stage-chip"
                            wire:click="clearPersonalHubSpotStageView" aria-label="Limpar etapa da minha carteira"
                            title="Remover filtro da etapa da sua carteira">
                        <span>Minha carteira · {{ $personalHubSpotStage }}</span>
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor"
                             stroke-width="1.9" stroke-linecap="round" aria-hidden="true">
                            <path d="M6 6l12 12M18 6 6 18"/>
                        </svg>
                        <span class="sr-only">Limpar etapa</span>
                    </button>
                @endif

            </div>
            <div class="lf364-list-results">
                <strong>{{ number_format($dueActionOnly ? $this->dueHubSpotTasks->total() : ($globalHubSpotStage !== '' ? $this->globalHubSpotStageDeals->total() : ($personalHubSpotStage !== '' ? $this->personalHubSpotStageDeals->total() : $this->leads->total())), 0, ',', '.') }} {{ $dueActionOnly ? 'tarefas encontradas' : ($globalHubSpotStage !== '' || $personalHubSpotStage !== '' ? 'negócios na etapa' : 'leads encontrados') }}</strong>
                <span>{{ $dueActionOnly ? 'Cada tarefa aparece uma vez, inclusive sem CNPJ' : 'Ordenados por atenção comercial e score' }}</span>
            </div>
        </div>

        {{-- Controles de seleção em faixa própria: nunca sobrepor o contador. --}}
        <div class="lf364-selection-bar" data-testid="leads-selection-bar"
             x-show="$wire.dueActionOnly ? dueSelectedIds.length > 0 : (($wire.globalHubSpotStage !== '' || $wire.personalHubSpotStage !== '') ? stageSelectedIds.length > 0 : selectedIds.length > 0)" x-cloak aria-live="polite" role="status">
            <div class="lf364-selection-message">
                <span class="lf364-selection-indicator" aria-hidden="true"></span>
                <strong x-text="$wire.dueActionOnly ? dueSelectedIds.length : (($wire.globalHubSpotStage !== '' || $wire.personalHubSpotStage !== '') ? stageSelectedIds.length : selectedIds.length)"></strong>
                 <span x-text="$wire.dueActionOnly ? 'tarefas selecionadas' : (($wire.globalHubSpotStage !== '' || $wire.personalHubSpotStage !== '') ? 'negócios selecionados' : 'leads selecionados')"></span>
            </div>
            <button type="button" class="lf364-selection-clear"
                    x-on:click="selectedIds = []; stageSelectedIds = []; dueSelectedIds = []; $el.closest('.rf-list-panel').querySelectorAll('input[type=checkbox]').forEach(box => box.checked = false)">
                Limpar seleção
            </button>
        </div>

        <div class="rf-list-scroll">
            @if ($dueActionOnly)
                @include('partials.leads-due-tasks')
            @elseif (($globalHubSpotStage !== '' && $this->isCommercialManager()) || $personalHubSpotStage !== '')
                @include('partials.leads-global-stage-list')
            @else

            <div class="rf-list-head">

                <div>
                    Empresa
                </div>

                <div>
                    Score / ICP
                </div>

                <div>
                    Situação comercial
                </div>

                <div>
                    Etapa HubSpot
                </div>

                <div>
                    Próxima ação
                </div>

                <div>
                    Responsável
                </div>

                <div>
                    Ações
                </div>

            </div>


            {{-- Cabeçalho da lista V13; cabeçalho anterior fica como fallback no Blade. --}}
            <div class="lv13-list-head" aria-label="Colunas da listagem de leads">
                <label class="lv13-check" title="Selecionar leads desta página">
                    <input type="checkbox" aria-label="Selecionar leads desta página"
                           x-on:change="selectedIds = $event.target.checked ? (@js($this->leads->getCollection()->pluck('id')->values()->all())).map(String) : []">
                </label>
                <span>Empresa</span><span>Score / ICP</span><span>Situação comercial</span>
                <span>Etapa HubSpot</span><span>Próxima ação</span>
                <span>Responsável</span><span>Ações</span>
            </div>

            {{-- EC_PROSPECTOR_V52: resolver os rótulos em lote, sem consultas por linha. --}}
            @php
                $v52CommercialByCompany = app(\App\Services\LeadCommercialSituationService::class)
                    ->forCompanies($this->leads->getCollection());
            @endphp

            @forelse (
                $this->leads
                as $lead
            )

                @php
                    $score =
                        $lead->sdrScore;

                    $icpScore =
                        $lead->icpScore;

                    $crmCheck =
                        $lead->crmCheck;

                    $export =
                        $lead->exportIntelligence;

                    $matrix =
                        $lead->matrix;

                    $hubSpotLead =
                        $lead->hubSpotLead;

                    $hubSpotSyncedAt =
                        $hubSpotLead
                            ?->status_synced_at;

                    $hubSpotSyncMinutes =
                        $hubSpotSyncedAt
                            ? max(
                                0,
                                (int) floor(
                                    $hubSpotSyncedAt
                                        ->diffInSeconds(
                                            now()
                                        )
                                    / 60
                                )
                            )
                            : null;

                    $hubSpotSyncLabel =
                        match (true) {
                            $hubSpotSyncedAt === null =>
                                'HubSpot ainda não verificado',

                            $hubSpotSyncMinutes <= 1 =>
                                'HubSpot verificado agora',

                            $hubSpotSyncMinutes < 60 =>
                                'HubSpot verificado há '
                                .$hubSpotSyncMinutes
                                .' min',

                            $hubSpotSyncMinutes < 1440 =>
                                'HubSpot verificado há '
                                .max(
                                    1,
                                    (int) floor(
                                        $hubSpotSyncMinutes
                                        / 60
                                    )
                                )
                                .' h',

                            default =>
                                'HubSpot verificado em '
                                .$hubSpotSyncedAt
                                    ->format(
                                        'd/m H:i'
                                    ),
                        };

                    $hubSpotSyncClass =
                        match (true) {
                            $hubSpotSyncMinutes === null =>
                                'is-old',

                            $hubSpotSyncMinutes <= 10 =>
                                '',

                            $hubSpotSyncMinutes <= 30 =>
                                'is-aging',

                            default =>
                                'is-old',
                        };

                    $hubSpotRefreshRequestedAt =
                        $this
                            ->hubSpotRefreshRequestedAt[
                                $lead->id
                            ]
                        ?? null;

                    $hubSpotRefreshPending =
                        is_numeric(
                            $hubSpotRefreshRequestedAt
                        )
                        && (
                            $hubSpotSyncedAt === null
                            || $hubSpotSyncedAt
                                ->getTimestamp()
                                < (int)
                                    $hubSpotRefreshRequestedAt
                        );

                    $leadWorkState =
                        $lead->leadWorkState;

                    $assignedUser =
                        $leadWorkState
                            ?->assignedUser;

                    $snapshot =
                        data_get(
                            $hubSpotLead?->metadata
                                ?? [],
                            'qualification_snapshot',
                            []
                        );

                    if (! is_array($snapshot)) {
                        $snapshot = [];
                    }

                    $displayScore =
                        is_numeric(
                            $snapshot['score']
                                ?? null
                        )
                            ? (int) $snapshot['score']
                            : (int) (
                                $score?->score
                                ?? 0
                            );

                    $displayScore =
                        max(
                            0,
                            min(
                                100,
                                $displayScore
                            )
                        );

                    $displayPriority =
                        is_string(
                            $snapshot['priority']
                                ?? null
                        )
                            ? $snapshot['priority']
                            : (
                                $score?->priority
                                ?? 'low'
                            );

                    if (
                        ! in_array(
                            $displayPriority,
                            [
                                'very_high',
                                'high',
                                'medium',
                                'low',
                            ],
                            true
                        )
                    ) {
                        $displayPriority =
                            'low';
                    }

                    $commercialStatus =
                        $hubSpotLead
                            ?->commercial_status;

                    if (
                        ! in_array(
                            $commercialStatus,
                            [
                                'new',
                                'known',
                                'client',
                                'reprospecting',
                            ],
                            true
                        )
                    ) {
                        $commercialStatus =
                            match (
                                $crmCheck?->status
                            ) {
                                'not_found' =>
                                    'new',

                                'client' =>
                                    'client',

                                'prospected' =>
                                    'reprospecting',

                                default =>
                                    'known',
                            };
                    }

                    $commercialLabel =
                        match (
                            $commercialStatus
                        ) {
                            'new' =>
                                'Novo',

                            'client' =>
                                'Cliente',

                            'reprospecting' =>
                                'Reprospecção',

                            default =>
                                'Conhecido',
                        };

                    $commercialClass =
                        match (
                            $commercialStatus
                        ) {
                            'new' =>
                                'rf-commercial-new',

                            'client' =>
                                'rf-commercial-client',

                            'reprospecting' =>
                                'rf-commercial-reprospecting',

                            default =>
                                'rf-commercial-known',
                        };

                    $currentWorkStatus =
                        $hubSpotLead
                            ?->work_status
                        ?? 'new';

                    // A25.5: a fila de reprospecção apresenta a situação do filtro,
                    // não um status legado (como "Em contato") para um lead já inativo.
                    $v52VisibleStatus = $crmSituation === 'reprospecting'
                        ? 'reprospecting'
                        : ($v52CommercialByCompany[(int) $lead->id] ?? $currentWorkStatus);

                    $workClass =
                        match (
                            $currentWorkStatus
                        ) {
                            'contacting' =>
                                'rf-work-contacting',

                            'waiting' =>
                                'rf-work-waiting',

                            'future' =>
                                'rf-work-future',

                            'reprospecting' =>
                                'rf-work-reprospecting',

                            default =>
                                'rf-work-new',
                        };

                    $priorityClass =
                        match (
                            $displayPriority
                        ) {
                            'very_high' =>
                                'rf-priority-high',

                            'high' =>
                                'rf-priority-high',

                            'medium' =>
                                'rf-priority-medium',

                            default =>
                                'rf-priority-low',
                        };

                    $crmDeals =
                        $this->crmDeals(
                            $crmCheck
                        );

                    $visibleDeals =
                        array_slice(
                            $crmDeals,
                            0,
                            2
                        );

                    $hiddenDeals =
                        array_slice(
                            $crmDeals,
                            2
                        );

                    $hiddenDealCount =
                        count(
                            $hiddenDeals
                        );

                    $hiddenStagesTitle =
                        implode(
                            ' · ',
                            array_map(
                                static fn (
                                    array $deal
                                ): string => (string) (
                                    $deal[
                                        'stage'
                                    ]
                                    ?? ''
                                ),
                                $hiddenDeals
                            )
                        );

                    $dealCount =
                        count(
                            $crmDeals
                        );

                    $hubSpotUrl =
                        $this->hubSpotCompanyUrl(
                            $crmCheck
                        );

                    $hubSpotDealUrl =
                        $this->hubSpotDealUrl(
                            $hubSpotLead
                        );

                    $hubSpotActionUrl =
                        $hubSpotDealUrl
                        ?? $hubSpotUrl;

                    $reprospectingInfo =
                        $this->reprospectingInfo(
                            $hubSpotLead
                        );

                    $scoreReasons =
                        $this->scoreReasons(
                            $score
                        );


                    /*
                     * Hierarquia visual da fila.
                     *
                     * Não altera classificação ou
                     * filtros: apenas transforma os
                     * dados já existentes em um resumo
                     * operacional para leitura rápida.
                     */
                    $leadIsOverdue =
                        $currentWorkStatus
                            === 'waiting'
                        && $hubSpotLead
                            ?->last_task_due_at
                            ?->isPast();

                    $leadIsDueToday =
                        $currentWorkStatus
                            === 'waiting'
                        && $hubSpotLead
                            ?->last_task_due_at
                            !== null
                        && ! $leadIsOverdue
                        && $hubSpotLead
                            ->last_task_due_at
                            ->isToday();

                    $leadCanReprospect =
                        is_array(
                            $reprospectingInfo
                        )
                        && (
                            $reprospectingInfo[
                                'eligible'
                            ]
                            ?? false
                        ) === true;

                    $leadAttentionLabel =
                        match (true) {
                            $leadIsOverdue =>
                                'Atrasado',

                            $leadIsDueToday =>
                                'Ação hoje',

                            $leadCanReprospect =>
                                'Reprospecção pronta',

                            $currentWorkStatus
                                === 'contacting' =>
                                    'Em andamento',

                            $currentWorkStatus
                                === 'waiting' =>
                                    'Aguardando retorno',

                            $currentWorkStatus
                                === 'future' =>
                                    'Agendado',

                            $currentWorkStatus
                                === 'refused' =>
                                    'Recusou',

                            $currentWorkStatus
                                === 'converted' =>
                                    'Convertido',

                            $currentWorkStatus
                                === 'discarded' =>
                                    'Descartado',

                            default =>
                                'Novo lead',
                        };

                    $leadAttentionClass =
                        match (true) {
                            $leadIsOverdue =>
                                'is-danger',

                            $leadIsDueToday =>
                                'is-warning',

                            $leadCanReprospect =>
                                'is-reprospecting',

                            $currentWorkStatus
                                === 'contacting' =>
                                    'is-progress',

                            $currentWorkStatus
                                === 'converted' =>
                                    'is-success',

                            $currentWorkStatus
                                === 'discarded' =>
                                    'is-muted',

                            default =>
                                'is-primary',
                        };

                    $leadPrimaryAction =
                        $currentWorkStatus
                            === 'waiting'
                        && $leadIsOverdue
                            ? 'Retomar contato'
                            : $this
                                ->nextActionLabel(
                                    $hubSpotLead
                                );

                    // No recorte de reprospecção, a ação reflete o objetivo do filtro.
                    if ($crmSituation === 'reprospecting') {
                        $leadPrimaryAction = 'Retomar contato';
                    }
                @endphp


                <article
                    wire:key="lead-rf-{{ $lead->id }}"
                    class="
                        rf-lead-row
                        rf-row-{{ $displayPriority }}
                        {{
                            $leadIsOverdue
                                ? 'rf-row-overdue'
                                : ''
                        }}

                        {{
                            $leadIsDueToday
                                ? 'rf-row-due-today'
                                : ''
                        }}

                        {{
                            $leadCanReprospect
                                ? 'rf-row-reprospecting-ready'
                                : ''
                        }}
                    "
                >

                                        {{-- Resumo compacto V13, preservando o bloco completo abaixo. --}}
                    <div class="lv13-lead-line" x-bind:class="{ 'is-selected': selectedIds.includes('{{ $lead->id }}') }">
                        <label class="lv13-check" title="Selecionar {{ $lead->corporate_name }}">
                            <input type="checkbox" value="{{ $lead->id }}" x-model="selectedIds" aria-label="Selecionar {{ $lead->corporate_name }}">
                        </label>

                        <div class="lv13-company">
                            <span class="lv13-company-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(trim((string) $lead->corporate_name), 0, 1)) }}</span>
                            <span class="lv13-company-body">
                                <a class="lv13-company-name" href="{{ route('companies.show', $lead) }}" wire:navigate>{{ $lead->corporate_name }}</a>
                                <small>CNPJ {{ $matrix?->cnpj ? \App\Support\Cnpj::format($matrix->cnpj) : $lead->cnpj_root }}</small>
                                <small>{{ $matrix?->state ?: 'UF não informada' }}@if ($matrix?->municipality_name) · {{ $matrix->municipality_name }}@endif</small>
                            </span>
                        </div>

                        <div class="lv13-score">
                            <strong>{{ $displayScore }}/100</strong>
                            <span class="lv13-score-track"><i style="width: {{ $displayScore }}%"></i></span>
                            <span class="lv13-icp">ICP {{ $icpScore?->grade ?? '—' }}</span>
                        </div>

                        <div class="lv13-status">
                            <span class="lv13-pill lv13-status--{{ $v52VisibleStatus }}">{{ $this->workStatusLabel($v52VisibleStatus) }}</span>
                            @php
                                $taxTone = $lead->mei_option === true ? 'mei'
                                    : ($lead->simples_option === true ? 'simples'
                                    : ($lead->simples_option === false && $lead->mei_option === false ? 'not-opted' : 'unknown'));
                                $taxLabel = match ($taxTone) {
                                    'mei' => 'MEI · SIMEI',
                                    'simples' => 'Simples Nacional',
                                    'not-opted' => 'Não optante',
                                    default => 'Regime não informado',
                                };
                            @endphp
                            <span class="ec-tax-badge is-{{ $taxTone }}" title="Situação fiscal informada pela Receita ou API, quando disponível">{{ $taxLabel }}</span>
                            <small>{{ $leadIsOverdue ? 'Follow-up atrasado' : ($leadIsDueToday ? 'Ação hoje' : match ($v52VisibleStatus) {
                                'known' => 'Atividade HubSpot nos últimos 30 dias',
                                'reprospecting' => 'Sem atividade registrada há 90 dias ou mais',
                                'client' => 'Cliente convertido no HubSpot',
                                default => $this->workContext($hubSpotLead),
                            }) }}</small>
                        </div>

                        <div class="lv13-stage">
                            @if ($visibleDeals !== [])
                                @php
                                    $lv13First = $visibleDeals[0];
                                    $lv13Stage = (string) ($lv13First['stage'] ?? 'Etapa não informada');
                                    $lv13StageLower = mb_strtolower($lv13Stage);
                                    $lv13StageTone = match (true) {
                                        str_contains($lv13StageLower, 'recus'), str_contains($lv13StageLower, 'descart') => 'red',
                                        str_contains($lv13StageLower, 'frio') => 'blue',
                                        str_contains($lv13StageLower, 'qualific') => 'purple',
                                        str_contains($lv13StageLower, 'oportunidade') => 'teal',
                                        default => 'neutral',
                                    };
                                @endphp
                                <span class="lv13-pill lv13-stage--{{ $lv13StageTone }}" title="{{ $lv13Stage }}">{{ \Illuminate\Support\Str::limit($lv13Stage, 24) }}</span>
                                @if ($hiddenDealCount > 0)<small>+{{ $hiddenDealCount }} etapa(s)</small>@endif
                            @else
                                <small>Sem negócio vinculado</small>
                            @endif
                        </div>

                        <div class="lv13-next {{ $leadIsOverdue ? 'rd01-due-overdue' : ($leadIsDueToday ? 'rd01-due-today' : '') }}">
                            <strong>{{ $leadPrimaryAction }}</strong>
                            @if ($leadIsOverdue)
                                <span class="rd01-deadline-label rd01-deadline-overdue">Prazo vencido</span>
                            @elseif ($leadIsDueToday)
                                <span class="rd01-deadline-label rd01-deadline-today">Hoje</span>
                            @endif
                            @if ($hubSpotLead?->last_task_due_at)
                                <time datetime="{{ $hubSpotLead->last_task_due_at->toIso8601String() }}">{{ $hubSpotLead->last_task_due_at->format('d/m/Y') }}</time>
                            @elseif ($hubSpotLead?->last_activity_at)
                                <small>Interação: {{ $hubSpotLead->last_activity_at->format('d/m/Y') }}</small>
                            @endif
                        </div>

                        <div class="lv13-owner {{ $assignedUser === null ? 'rd01-owner-empty' : '' }}">
                            <span class="lv13-owner-avatar" aria-hidden="true">{{ $assignedUser ? mb_strtoupper(mb_substr($assignedUser->name, 0, 2)) : '—' }}</span>
                            <span class="lv13-owner-name">{{ $assignedUser?->name ?? 'Sem responsável' }}</span>
                        </div>

                        <div class="lv23-actions" aria-label="Ações comerciais de {{ $lead->corporate_name }}">
                            <a href="{{ route('companies.show', $lead) }}" wire:navigate title="Abrir dossiê completo" class="lf37-row-action lf37-dossier-action"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/></svg><span class="lf37-action-sr">Dossiê ↗</span><span aria-hidden="true">Dossiê</span></a>
                            @if ($hubSpotActionUrl)
                                <a href="{{ $hubSpotActionUrl }}" target="_blank" rel="noopener noreferrer"
                                   class="lv23-hubspot lf37-row-action lf37-hubspot-action" title="Abrir no HubSpot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3h7v7M10 14 21 3"/><path d="M20 13v5a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h5"/></svg><span class="lf37-action-sr">HubSpot ↗</span><span aria-hidden="true">HubSpot</span></a>
                            @endif
                            @if ($this->isCommercialManager() && $assignedUser === null)
                                <button type="button" wire:click="claimLead({{ $lead->id }})"
                                        wire:loading.attr="disabled" title="Atribuir este lead a mim">Assumir lead</button>
                            @endif
                            @if ($reprospectingInfo)
                                <small class="lv23-reprospecting-hint">{{ $reprospectingInfo['message'] ?? '' }}</small>
                                @if (($reprospectingInfo['eligible'] ?? false) && $hubSpotLead)
                                    <button type="button" wire:click="resumeLead({{ $hubSpotLead->id }})"
                                            wire:confirm="Retomar este lead no HubSpot?" wire:loading.attr="disabled">Retomar lead</button>
                                @endif
                            @endif
                        </div>
                    </div>

                    </article>


            @empty

                <div class="rf-empty-state lf43-empty-state">
                    {{-- EC_PROSPECTOR_V43: apresentação compacta sem lupa escura gigante. --}}
                    <span class="lf43-empty-visual" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="4.5" y="4.5" width="15" height="15" rx="3"/>
                            <path d="M8 10h8M8 14h5"/>
                        </svg>
                    </span>
                    <strong>
                        Nenhum lead encontrado
                    </strong>

                    <span>
                        @if ($globalHubSpotStage !== '')
                            Nenhuma empresa deste negócio está vinculada à fila fiscal. Identifique o CNPJ na lista de negócios do HubSpot acima.
                        @elseif ($dueActionOnly)
                            Nenhuma tarefa aberta com esse vencimento foi encontrada nas empresas da sua carteira.
                        @elseif ($owner === 'unassigned')
                            Nenhuma empresa sem responsável corresponde aos filtros.
                        @else
                            Nenhuma empresa corresponde aos filtros atuais. Você pode limpar os filtros para voltar à fila completa.
                        @endif
                    </span>
                    @if ($dueActionOnly || $owner !== '' || $search !== '' || $globalHubSpotStage !== '' || $crm !== '')
                        <button type="button" class="lf43-empty-reset" wire:click="clearFilters">Limpar filtros e ver todos</button>
                    @endif
                </div>

            @endforelse

            @endif

        </div>

        @if (! $dueActionOnly && $globalHubSpotStage === '' && $personalHubSpotStage === '' && $this->leads->hasPages())

            <div class="rf-pagination">

                <div class="rf-pagination-info">

                    Exibindo

                    <strong>
                        {{
                            $this->leads
                                ->firstItem()
                        }}
                    </strong>

                    a

                    <strong>
                        {{
                            $this->leads
                                ->lastItem()
                        }}
                    </strong>

                    de

                    <strong>
                        {{
                            number_format(
                                $this->leads
                                    ->total(),
                                0,
                                ',',
                                '.'
                            )
                        }}
                    </strong>

                    leads

                </div>


                <div class="rf-pagination-buttons">

                    <button
                        type="button"
                        wire:click="previousPage"
                        @disabled(
                            $this->leads
                                ->onFirstPage()
                        )
                        class="rf-page-btn"
                    >
                        ‹
                    </button>


                    @php
                        $currentPage =
                            $this->leads
                                ->currentPage();

                        $lastPage =
                            $this->leads
                                ->lastPage();

                        $startPage =
                            max(
                                1,
                                $currentPage - 2
                            );

                        $endPage =
                            min(
                                $lastPage,
                                $currentPage + 2
                            );
                    @endphp


                    @for (
                        $page = $startPage;
                        $page <= $endPage;
                        $page++
                    )

                        <button
                            type="button"
                            wire:click="
                                gotoPage(
                                    {{ $page }}
                                )
                            "
                            class="
                                rf-page-btn
                                {{
                                    $page
                                    === $currentPage
                                        ? 'is-active'
                                        : ''
                                }}
                            "
                        >
                            {{ $page }}
                        </button>

                    @endfor


                    <button
                        type="button"
                        wire:click="nextPage"
                        @disabled(
                            ! $this->leads
                                ->hasMorePages()
                        )
                        class="rf-page-btn"
                    >
                        ›
                    </button>

                </div>

            </div>

        @endif

    </section>

    @endif



    {{-- Empresas do HubSpot sem CNPJ também aparecem na busca geral. --}}
    {{-- EC_PROSPECTOR_V42: busca geral preserva lista fiscal e permite vincular CRM sem CNPJ. --}}
    @if (! $hubSpotOnly && $this->isCommercialManager() && (
        $linkingHubSpotCompanyId !== null
        || (trim($search) !== '' && $this->hubSpotOnlyLeads->total() > 0)
    ))
        <div class="lf361-crm-secondary lf42-crm-inline-results">
            <div class="lf42-crm-inline-heading">
                <strong>Encontramos no HubSpot, sem CNPJ vinculado</strong>
                <span>Identifique a empresa diretamente aqui, sem sair da fila comercial.</span>
            </div>
            @include('partials.hubspot-unmatched-leads')
        </div>
    @endif
</div>

</div>
