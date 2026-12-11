{{-- EC_PROPOSALS_V28 --}}
@php
    // EC_PROPOSAL_PERFORMANCE_V3020
    $histData = $histData ?? app(\App\Services\Proposals\HistoricalProposalReadModel::class)->listing(request());
    // EC_PROPOSAL_LIST_ACTIONS_V308
    $histPage = $histData['page'];
    $histDealLinksV308 = \App\Services\Proposals\ProposalListActionsV308::dealLinks($histPage->getCollection());
    // EC_CRM_CONFIRMATION_V3012
    $histCrmContexts3012 = \App\Services\Proposals\ProposalCrmLinkLabelV3011::contexts($histPage->getCollection());
    $histFinanceRows = \Illuminate\Support\Facades\DB::table('ec_proposal_history_metadata')
        ->whereIn('proposal_id', $histPage->getCollection()->pluck('id')->all())
        ->get(['proposal_id', 'document_sha256', 'evidence', 'crm_company_id', 'crm_deal_id'])->keyBy('proposal_id');
    $crmCompanyNames = \Illuminate\Support\Facades\DB::table('hubspot_companies')->whereIn('id',$histFinanceRows->pluck('crm_company_id')->filter()->unique()->values()->all())->pluck('name','id');
    $crmDealNames = \Illuminate\Support\Facades\DB::table('hubspot_deals')->whereIn('id',$histFinanceRows->pluck('crm_deal_id')->filter()->unique()->values()->all())->get(['id','name','stage_label'])->keyBy('id');
    $serviceNames = ['LICENCIAMENTO'=>'Licenciamento','RETROATIVAS'=>'Retroativas','ACOMPANHAMENTO'=>'Acompanhamento','DFE'=>'DF-e','NFSE'=>'NFS-e'];
    // Redesign 04: use one explicit Blade PHP block.
    $rd04ProposalCards = [
        'total'=>['Propostas cadastradas','Não inclui as arquivadas'],
        'draft'=>['Rascunhos','Em preparação'],
        'sent'=>['Emitidas / enviadas','Sem aceite identificado'],
        'accepted'=>['Aceitas','Aceite formal, individual ou indicado pelo negócio'],
        'declined'=>['Recusadas','Recusa formal, individual ou indicada pelo negócio'],
        'presented'=>['Apresentadas','Em negociação'],
        'waiting'=>['Em espera','Oportunidade futura'],
        'discarded'=>['Descartadas','Situação no HubSpot'],
        'no_hubspot'=>['Sem negócio no HubSpot','Ausência de negócio confirmada'],
    ];
@endphp
@include('proposals.historical.styles-v2')
<div class="ecp-history">
    {{-- EC_NO_HUBSPOT_KPI_V3013 --}}
    <div class="rd04-kpi-summary" aria-label="Indicadores de propostas">
        <div class="ecp-kpis rd04-kpi-primary">
            @foreach(['total', 'draft', 'accepted'] as $histKey)
                <a class="ecp-kpi {{ $histKey === 'accepted' ? 'ecp-kpi-accepted' : '' }} {{ ($histData['status'] === $histKey || ($histKey === 'total' && $histData['status'] === '')) ? 'ecp-kpi-active' : '' }}" href="{{ url('/propostas').($histKey === 'total' ? '' : '?hist_status='.$histKey) }}">
                    <span class="ecp-label">{{ $rd04ProposalCards[$histKey][0] }}</span>
                    <strong>{{ number_format($histData['counts'][$histKey],0,',','.') }}</strong>
                    <span class="ecp-sub">{{ $rd04ProposalCards[$histKey][1] }}</span>
                </a>
            @endforeach
        </div>
        <details class="rd04-more-kpis" @if(in_array($histData['status'], ['sent', 'declined', 'presented', 'waiting', 'discarded', 'no_hubspot'], true)) open @endif>
            <summary>Resumo completo <span>Outros indicadores comerciais</span></summary>
            <div class="ecp-kpis rd04-kpi-secondary">
                @foreach(['sent', 'declined', 'presented', 'waiting', 'discarded', 'no_hubspot'] as $histKey)
                    <a class="ecp-kpi {{ $histKey === 'accepted' ? 'ecp-kpi-accepted' : '' }} {{ ($histData['status'] === $histKey || ($histKey === 'total' && $histData['status'] === '')) ? 'ecp-kpi-active' : '' }}" href="{{ url('/propostas').($histKey === 'total' ? '' : '?hist_status='.$histKey) }}">
                        <span class="ecp-label">{{ $rd04ProposalCards[$histKey][0] }}</span>
                        <strong>{{ number_format($histData['counts'][$histKey],0,',','.') }}</strong>
                        <span class="ecp-sub">{{ $rd04ProposalCards[$histKey][1] }}</span>
                    </a>
                @endforeach
            </div>
        </details>
    </div>
    <section class="ecp-panel">
        <div class="ecp-head">
            <div><h2>{{ $histData['status'] === 'archived' ? 'Propostas arquivadas' : ($histData['status'] === 'no_hubspot' ? 'Propostas sem negócio no HubSpot' : 'Todas as propostas') }}</h2><p class="ecp-sub">Valores e documentos originais, sem recalcular o histórico.</p></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a class="ecp-btn" href="{{ route('proposals.index', ['hist_status'=>'archived']) }}">Arquivadas ({{ $histData['counts']['archived'] }})</a>
                @if($histData['status'] === 'archived')<a class="ecp-btn" href="{{ route('proposals.index') }}">Voltar à lista ativa</a>@endif
                <a class="ecp-btn" href="{{ route('proposals.import.page') }}">Importar histórico</a>
            </div>
        </div>
        <form action="{{ url('/propostas') }}" method="GET" class="ecp-filter">
            <label class="ecp-search">Cliente, contato, responsável ou número<input name="hist_q" value="{{ $histData['q'] }}" placeholder="Pesquisar proposta..." maxlength="200"></label>
            <label>Serviço<select name="hist_service"><option value="">Todos</option>@foreach($serviceNames as $key=>$value)<option value="{{ $key }}" @selected($histData['service']===$key)>{{ $value }}</option>@endforeach</select></label>
            <label>Situação<select name="hist_status"><option value="">Todas</option>@foreach(['draft'=>'Rascunho','sent'=>'Emitida / enviada','accepted'=>'Aceita','accepted_review'=>'Aceites pelo negócio · revisar','declined'=>'Recusada','presented'=>'Apresentada / em negociação','waiting'=>'Em espera','discarded'=>'Descartada','out_of_focus'=>'Fora de foco','partially_accepted'=>'Aceite parcial','archived'=>'Arquivadas','no_hubspot'=>'Sem negócio no HubSpot'] as $key=>$value)<option value="{{ $key }}" @selected($histData['status']===$key)>{{ $value }}</option>@endforeach</select></label>
            <label>Ano<input name="hist_year" value="{{ $histData['year'] }}" pattern="20[0-9]{2}" inputmode="numeric" maxlength="4" placeholder="Todos"></label>
            <div class="ecp-filter-actions"><button class="ecp-btn ecp-btn-primary" type="submit">Buscar</button><a class="ecp-btn" href="{{ url('/propostas') }}">Limpar</a></div>
        </form>
        <div class="ecp-scroll">
            <table class="ecp-table ecp-list">
                <thead><tr><th>Proposta</th><th>Cliente</th><th>Responsável</th><th>Serviço</th><th>Mensalidade / valor</th><th>Situação</th><th>Emissão</th><th>Ações</th></tr></thead>
                <tbody>
                @forelse($histPage as $histProposal)
                    @php
                        $historical = $histProposal->origin === 'imported';
                        $docName = $histData['names']->get($histProposal->id)?->first()?->original_name;
                        $title = $histProposal->getAttribute('hist_title') ?: ($historical ? ($docName ?: 'Proposta histórica') : ($histProposal->legacy_code ?: 'Proposta '.$histProposal->id));
                        // EC_REVISION_GROUP_V304
                        if (!$historical && $histProposal->proposal_numbers) { $title = 'Proposta EC '.implode(' / EC ', (array) $histProposal->proposal_numbers); }
                        $svc = \App\Services\Proposals\HistoricalProposalReadModel::labels($histProposal->getAttribute('hist_services') ?? $histProposal->service_codes);
                        $monthly = $historical ? $histProposal->getAttribute('hist_monthly_amount') : $histProposal->monthly_final;
                        $once = $historical ? $histProposal->getAttribute('hist_one_time_amount') : $histProposal->one_time_final;
                        $formal = $histProposal->status === 'accepted';
                        // EC_COMMERCIAL_STATUS_V30
                        // EC_CRM_VISIBILITY_V3010
                        // EC_CRM_DECISION_V309
                        $crmMode309 = (string)$histProposal->getAttribute('crm_decision_v309');
                        $effectiveV30 = (string) $histProposal->getAttribute('hist_effective_status');
                        $crmAccepted = !$formal && $effectiveV30 === 'accepted';
                        $priorCrmV29 = $crmMode309 === 'automatic' && $historical && !$crmAccepted && $effectiveV30 === 'imported' && $histProposal->getAttribute('hist_commercial_status') === 'accepted_crm';
                        $crmHistoryRow = $histFinanceRows->get($histProposal->id);
                        $rawEvidence = $crmHistoryRow?->evidence;
                        $listCrmCompany = $crmHistoryRow?->crm_company_id ? $crmCompanyNames->get($crmHistoryRow->crm_company_id) : null;
                        $listCrmDeal = $crmHistoryRow?->crm_deal_id ? $crmDealNames->get($crmHistoryRow->crm_deal_id) : null;
                        $evidence = json_decode(is_string($rawEvidence) ? $rawEvidence : '{}', true) ?: [];
                        $reviewV24 = $historical ? (($evidence['review_v24']['version'] ?? null) === 24 ? $evidence['review_v24'] : ((($evidence['review_v23']['version'] ?? null) === 23 ? $evidence['review_v23'] : ((($evidence['review_v22']['version'] ?? null) === 22 ? $evidence['review_v22'] : (((($evidence['review_v21']['version'] ?? null) === 21 ? $evidence['review_v21'] : ((($evidence['review_v20']['version'] ?? null) === 20 ? $evidence['review_v20'] : ((($evidence['review_v19']['version'] ?? null) === 19 ? $evidence['review_v19'] : (($evidence['review_v18']['version'] ?? null) === 18 ? $evidence['review_v18'] : (($evidence['review_v17']['version'] ?? null) === 17 ? $evidence['review_v17'] : (($evidence['review_v16']['version'] ?? null) === 16 ? $evidence['review_v16'] : (($evidence['review_v15']['version'] ?? null) === 15 ? $evidence['review_v15'] : (($evidence['review_v14']['version'] ?? null) === 14 ? $evidence['review_v14'] : []))))))))))))))))) : [];
                        // EC_DOCUMENT_REVIEW_V3015 — revisão documental precede a extração automática.
                        $documentReviewV3015 = $evidence['document_review_v3015'] ?? [];
                        if (($documentReviewV3015['version'] ?? null) === 3015) {
                            if (is_array($documentReviewV3015['display'] ?? null)) {
                                $reviewV24 = $documentReviewV3015['display'];
                            } elseif ($reviewV24 && !empty($documentReviewV3015['issued_on'])) {
                                $reviewV24['issued_on'] = $documentReviewV3015['issued_on'];
                            }
                        }
                        $finance = $evidence['finance_v2'] ?? [];
    $reviewV13 = $evidence['review_v13'] ?? [];
    $priceV13 = $reviewV13['price'] ?? [];
    $signatureV13 = $reviewV13['signature'] ?? [];
    $verifiedV13 = in_array($priceV13['state'] ?? '', ['identified','rounding'], true);
    $finance = array_replace($finance, $reviewV13['volumes'] ?? [], $reviewV13['extra_finance'] ?? [], $verifiedV13 ? ($priceV13['finance'] ?? []) : []);
    if ($verifiedV13 && !empty($priceV13['table']['bands'])) {
        $finance = array_replace($finance, array_intersect_key($priceV13['table'], array_flip(['bands','table_total','table_quantity'])));
        $finance['legacy_table'] = true;
        $finance['band_conflict'] = false;
    }
    if ($verifiedV13 && isset($priceV13['monthly'])) { $finance['monthly_state'] = 'identified'; }
    if ($verifiedV13 && isset($priceV13['one_time'])) { $finance['one_time_state'] = 'identified'; if (($priceV13['kind'] ?? '') === 'one_time_components') { $finance['monthly_state'] = 'not_applicable'; $finance['billing_mode'] = 'historical_bundle_one_time'; $finance['components'] = $priceV13['components']; } }

                        $billingV12 = $historical ? ($evidence['billing_v12'] ?? []) : [];
                        $packageV12 = in_array($billingV12['kind'] ?? '', ['annual_package','recurring_with_extra'], true);
                        $identity = $evidence['identity_v3'] ?? [];
                        $nativeNumbers = (array) ($histProposal->proposal_numbers ?? []);
                        if (!$historical && $nativeNumbers) { $title = 'Proposta EC '.implode(' / ', $nativeNumbers); }
                        $responsible = $historical ? ($histProposal->getAttribute('hist_responsible_name') ?: ($identity['responsible_name'] ?? $histProposal->sales_responsible)) : $histProposal->sales_responsible;
                        $contact = $historical ? ($identity['recipient_name'] ?? $histProposal->client_contact) : $histProposal->client_contact;
                        $responsibleEmail = $historical ? ($histProposal->getAttribute('hist_responsible_email') ?: ($identity['responsible_email'] ?? null)) : null;
                        $implantation = $finance['implantation_amount'] ?? null;
                        $conditionalImplantation = ($finance['implantation_mode'] ?? '') === 'conditional';
                        // EC_IMPLANTATION_V306
                        $implantationV306 = $evidence['implantation_v306'] ?? [];
                        // EC_CISBRA_COVER_V307
                        if (!empty($implantationV306['cover_title'])) { $title = $implantationV306['cover_title']; }
                        if (($implantationV306['version'] ?? null) === 306) {
                            $implantation = $implantationV306['amount'];
                            $conditionalImplantation = $implantationV306['mode'] === 'conditional';
                        }
                        $nativeItems = !$historical ? (array) (($histProposal->price_snapshot ?? [])['items'] ?? []) : [];
                        $state = $finance['monthly_state'] ?? '';
                        $auditV11 = $evidence['audit_v11'] ?? [];
                        $monthlyAuditV11 = $auditV11['monthly'] ?? [];
                        if ($verifiedV13) { $monthlyAuditV11 = []; }
                        if ($historical && !empty($signatureV13['name'])) { $responsible = $signatureV13['name']; $responsibleEmail = $signatureV13['email'] ?? $responsibleEmail; } elseif ($historical && !empty($reviewV13['suspect_customer_name'])) { $responsible = 'A confirmar'; $responsibleEmail = null; }
                        $useV13Price = $historical && !$packageV12 && (isset($priceV13['monthly']) || isset($priceV13['one_time']) || !empty($priceV13['components']) || (!empty($priceV13['evidence']) && $monthly === null && $once === null));
                        $dateV13 = $reviewV13['issue']['date'] ?? null;
                        if ($reviewV24) { $responsible = $reviewV24['signer']; $contact = $reviewV24['contact']; $responsibleEmail = $reviewV24['responsible_email'] ?? $responsibleEmail; if (!str_starts_with(strtolower((string)$responsibleEmail), strtolower(explode(' ', $responsible)[0]).'@')) { $responsibleEmail = null; } }
                        // EC_DOCUMENT_REVIEW_V3016: correção documental pontual, não altera o vínculo CRM.
                        $documentReviewV3016 = $evidence['document_review_v3016'] ?? [];
                        $responsibilityV3016 = [];
                        if (($documentReviewV3016['version'] ?? null) === 3016) {
                            $responsibilityV3016 = $documentReviewV3016['responsibility'] ?? [];
                            if ($reviewV24) {
                                $reviewV24 = array_replace($reviewV24, [
                                    'setup_amount' => $documentReviewV3016['implantation']['amount'],
                                    'setup_mode' => $documentReviewV3016['implantation']['mode'] === 'conditional' ? 'conditional' : 'not_informed',
                                    'setup_note' => $documentReviewV3016['implantation']['note'],
                                ]);
                                unset($reviewV24['setup_summary']);
                                if (!empty($responsibilityV3016['name'])) {
                                    $reviewV24['signer'] = $responsibilityV3016['name'];
                                    $reviewV24['responsible_email'] = $responsibilityV3016['email'];
                                    $reviewV24['source_verification'] = trim(($reviewV24['source_verification'] ?? '').' '.$responsibilityV3016['note'].' '.$responsibilityV3016['source']);
                                }
                            }
                        }
                        if (!empty($responsibilityV3016['name'])) {
                            $responsible = $responsibilityV3016['name'];
                            $responsibleEmail = $responsibilityV3016['email'];
                        }
                        // EC_DOCUMENT_REVIEW_V3021 — evidência dos originais, sem recálculo.
                        $documentReviewV3021 = $evidence['document_review_v3021'] ?? [];
                        if (($documentReviewV3021['version'] ?? null) === 3021) {
                            $implantationV306 = array_replace($implantationV306 ?? [], $documentReviewV3021['implantation'], ['version'=>306]);
                            $implantation = $documentReviewV3021['implantation']['amount'];
                            $conditionalImplantation = $documentReviewV3021['implantation']['mode'] === 'conditional';
                            $finance['implantation_amount'] = $implantation;
                            $finance['implantation_mode'] = $documentReviewV3021['implantation']['mode'];
                            $finance['base_quantity'] = $documentReviewV3021['base_quantity'];
                            $finance['annual_quantity'] = $documentReviewV3021['annual_quantity'];
                            if ($reviewV24) {
                                $reviewV24['signer'] = $documentReviewV3021['name'];
                                $reviewV24['responsible_email'] = $documentReviewV3021['email'];
                                $reviewV24['base_quantity'] = $documentReviewV3021['base_quantity'];
                                $reviewV24['setup_amount'] = $implantation;
                                $reviewV24['setup_mode'] = $conditionalImplantation ? 'conditional' : 'stated';
                                $reviewV24['setup_note'] = $documentReviewV3021['implantation']['note'];
                                unset($reviewV24['setup_summary']);
                            }
                            $responsible = $documentReviewV3021['name'];
                            $responsibleEmail = $documentReviewV3021['email'];
                        }
                        $quoteConflictV11 = $historical && in_array($monthlyAuditV11['state'] ?? '', ['declared_table_conflict','conflict','conditional_review','previous_review'], true);
                        $declaredV11 = $monthlyAuditV11['declared_values'] ?? [];
                        $tableValuesV11 = $monthlyAuditV11['table_values'] ?? [];
                        $termsV10 = $finance['pricing_terms_v10'] ?? [];
                        $percentV10 = $historical && ($termsV10['kind'] ?? '') === 'percentage_addon';
                        $numberV10 = $evidence['finance_v10'] ?? [];
                        $bundle = $historical && ($finance['billing_mode'] ?? '') === 'historical_bundle_one_time';
                        $statusText = $formal ? 'Aceita formalmente' : ($crmAccepted ? 'Aceita' : ($priorCrmV29 ? 'Aceite anterior · conferir anexo' : (\App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$effectiveV30] ?? $effectiveV30)));
                        $statusClass = $formal || $crmAccepted ? 'ecp-chip-accepted' : ($historical || in_array($histProposal->status,['issued','sent'],true) ? 'ecp-chip-sent' : '');
                        // EC_EXCLUSIVE_NO_HUBSPOT_V3014
                        if ($effectiveV30 === 'no_hubspot') {
                            $statusText = \App\Services\Proposals\ProposalCommercialStatusV30::LABELS['no_hubspot'];
                            $statusClass = '';
                        }
                        // EC_DOCUMENT_REVIEW_V3024 — valores e condições do documento conferido.
                        $documentReviewV3024 = $evidence['document_review_v3024'] ?? [];
                        if (!is_array($documentReviewV3024) || ($documentReviewV3024['version'] ?? null) !== 3024) { $documentReviewV3024 = []; }
                        if ($documentReviewV3024) {
                            $dr3024 = $documentReviewV3024;
                            $implantation = $dr3024['implantation']['amount'];
                            $conditionalImplantation = $dr3024['implantation']['mode'] === 'conditional';
                            $implantationV306 = array_replace($implantationV306 ?? [], $dr3024['implantation'], ['version'=>306]);
                            unset($implantationV306['cover_number'], $implantationV306['filename_number']);
                            $finance['implantation_amount'] = $implantation;
                            $finance['implantation_mode'] = $dr3024['implantation']['mode'];
                            $finance['implantation_state'] = $dr3024['implantation']['state'];
                            $finance['base_quantity'] = $dr3024['base_quantity'];
                            $finance['annual_quantity'] = $dr3024['annual_quantity'];
                            $finance['monthly_state'] = 'identified';
                            $monthly = $dr3024['monthly'];
                            $monthlyText = \App\Services\Proposals\HistoricalProposalReadModel::money($monthly);
                            $docConditions3024 = array_filter([
                                'Teste'=>$dr3024['trial'], 'Pagamento'=>$dr3024['payment'],
                                'Tributos'=>$dr3024['net'] ? 'Valor líquido; tributos à parte.' : null,
                                'Volume anual informado'=>$dr3024['annual_quantity'] !== null ? number_format((int)$dr3024['annual_quantity'],0,',','.') : null,
                            ], static fn($v) => $v !== null && $v !== '');
                            // A revisão anterior permanece íntegra em evidence. A projeção é documental, não um aceite.
                            $reviewV24 = [
                                'version'=>3024, 'kind'=>'condicoes', 'principal_label'=>$dr3024['monthly_label'],
                                'principal'=>$monthly, 'monthly_summary'=>$monthly,
                                'setup_mode'=>match($dr3024['implantation']['mode']) {'conditional'=>'conditional','by_modality'=>'by_modality','not_stated'=>'not_informed',default=>'stated'},
                                'setup_amount'=>$implantation, 'setup_note'=>$dr3024['implantation']['note'],
                                'base_label'=>'Base mensal de documentos', 'base_quantity'=>$dr3024['base_quantity'],
                                'client'=>$dr3024['client'], 'contact'=>$dr3024['contact'], 'signer'=>$dr3024['signer'], 'responsible_email'=>$dr3024['responsible_email'],
                                'filename_number'=>$dr3024['filename_number'], 'cover_number'=>$dr3024['cover_number'], 'issued_on'=>$dr3024['issued_on'],
                                'scope'=>$dr3024['scope'], 'filename'=>$dr3024['file'], 'sha256'=>$dr3024['sha256'],
                                'scenarios'=>$dr3024['scenarios'], 'conditions'=>$docConditions3024,
                                'source_verification'=>$dr3024['implantation']['source'], 'notes'=>$dr3024['notes'],
                                'document_group'=>in_array($dr3024['group'], ['lar267','stc396'],true) ? $dr3024['group'] : null,
                            ];
                            $svc = $dr3024['services'];
                            $responsible = $dr3024['signer'];
                            $responsibleEmail = $dr3024['responsible_email'];
                            $contact = $dr3024['contact'];
                            $dateV13 = $dr3024['issued_on'];
                        }
                        $negotiated = $historical ? \App\Services\Proposals\NegotiatedProposalTerms::read($evidence, $crmHistoryRow?->document_sha256) : null;
                        if ($negotiated !== null) {
                            $title = $negotiated['title'];
                            $responsible = $negotiated['responsible_name'];
                            $responsibleEmail = $negotiated['responsible_email'];
                            $contact = $negotiated['contact'];
                            $svc = [$negotiated['service']];
                            $reviewV24 = [];
                            $documentReviewV3024 = [];
                            $implantationV306 = [];
                            $numberV10 = [];
                            $bundle = false;
                        }
                    @endphp
                    <tr>
                        <td><div class="ecp-name" title="{{ $title }}">{{ str_replace('_',' ',(string)$title) }}</div>@if(!$historical && (int)$histProposal->revision>0)<span class="ecp-sub">REV{{ $histProposal->revision }} · versão atual</span>@endif @if((int)$histProposal->getAttribute('pending_revisions_v304')>0)<span class="ecp-sub">Revisão em preparação</span>@endif@if(!empty($implantationV306['cover_number']))<span class="ecp-sub">Capa: EC {{ $implantationV306['cover_number'] }} · arquivo EC {{ $implantationV306['filename_number'] }}</span>@elseif($reviewV24)<span class="ecp-sub">{{ $reviewV24['cover_number'] === 'Não informado' ? 'Sem numeração na capa' : 'Capa: EC '.$reviewV24['cover_number'] }}@if($reviewV24['filename_number'] !== $reviewV24['cover_number']) · arquivo EC {{ $reviewV24['filename_number'] }}@endif</span>@elseif(!empty($numberV10['number_warning']))<span class="ecp-sub">Capa: EC {{ $numberV10['document_number'] }} · conferir número do arquivo</span>@elseif($histProposal->getAttribute('hist_number'))<span class="ecp-sub">EC {{ $histProposal->getAttribute('hist_year') }} / {{ $histProposal->getAttribute('hist_number') }}</span>@elseif(!empty($numberV10['document_number']))<span class="ecp-sub">EC {{ $numberV10['document_number'] }} · capa</span>@endif</td>
                        <td><div class="ecp-client">{{ $negotiated['client'] ?? $reviewV24['client'] ?? $identity['client_legal_name'] ?? $histProposal->client_name }}</div>@if($contact)<span class="ecp-sub">Contato: {{ $contact }}</span>@endif</td>
                        <td>{{ $responsible ?: 'Não identificado' }}@if($responsibleEmail)<span class="ecp-sub" style="overflow-wrap:anywhere">{{ $responsibleEmail }}</span>@endif</td>
                        <td>@if(!empty($reviewV24['scope']))<span class="ecp-service">{{ $reviewV24['scope'] }}</span>@else @forelse($svc as $code)<span class="ecp-service">{{ $bundle && $code === 'ACOMPANHAMENTO' ? 'Acompanhamento retroativo' : ($serviceNames[$code] ?? $code) }}</span>@empty<span class="ecp-sub">Não identificado</span>@endforelse @endif</td>
                        <td>
                            @if($negotiated !== null)
                                <div class="ecp-money">{{ \App\Services\Proposals\NegotiatedProposalTerms::money($negotiated['monthly_cents']) }}/mês</div>
                                <span class="ecp-sub">Condição comercial negociada · {{ $negotiated['revision_label'] }}</span>
                                @if($negotiated['setup_cents'] !== null)
                                    <span class="ecp-sub">Implantação única: {{ \App\Services\Proposals\NegotiatedProposalTerms::money($negotiated['setup_cents']) }}</span>
                                @endif
                                <span class="ecp-sub">Fluxo até {{ \App\Services\Proposals\NegotiatedProposalTerms::month($negotiated['last_monthly']) }}: {{ \App\Services\Proposals\NegotiatedProposalTerms::money($negotiated['total_cents']) }}</span>
                            @elseif($documentReviewV3024)
                                <div class="ecp-money">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($documentReviewV3024['monthly']) }}/mês</div>
                                @if($documentReviewV3024['monthly_label'] !== 'Mensalidade histórica')<span class="ecp-sub">{{ $documentReviewV3024['monthly_label'] }}</span>@endif
                                @if($documentReviewV3024['net'])<span class="ecp-sub">Valor líquido · tributos à parte</span>@endif
                                @if($documentReviewV3024['implantation']['mode'] === 'by_modality')
                                    <span class="ecp-sub">Implantação: R$ 2.000,00 isolada / isenta na contratação conjunta</span>
                                    <span class="ecp-sub">Retroativas: R$ 42.450,00 isoladas / R$ 27.592,50 na condição conjunta</span>
                                @elseif($conditionalImplantation)
                                    <span class="ecp-sub">Implantação condicional: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($implantation) }}</span>
                                @elseif($implantation !== null)
                                    <span class="ecp-sub">Implantação: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($implantation) }}</span>
                                @else
                                    <span class="ecp-sub">Sem implantação prevista</span>
                                @endif
                                @if(in_array($documentReviewV3024['group'], ['stc396','acp354','jbs418'],true))<span class="ecp-sub">Conferir divergências no documento</span>@endif
                                @if($documentReviewV3024['group'] === 'fv137')<span class="ecp-sub">Pós-fixada: conforme uso</span>@endif
                            @elseif($reviewV24)
                                @include('proposals.historical.review-list-v24')
                            @elseif($packageV12)
                                @include('proposals.historical.billing-list-v12')
                            @elseif($useV13Price && !$percentV10)
                                @include('proposals.historical.review-list-v13')
                            @elseif($percentV10)
                                <div class="ecp-money">+{{ str_replace('.', ',', (string)($termsV10['percent'] ?? '')) }}%</div><span class="ecp-sub">Sobre mensalidade vigente · condicional</span>
                            @elseif($svc === ['RETROATIVAS'] || $state === 'not_applicable')
                                @if($historical && $once !== null)<div class="ecp-money">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($once) }}</div><span class="ecp-sub">Pagamento único{{ $bundle && !empty($finance['bundle_estimated']) ? ' · estimado' : '' }}{{ !empty($termsV10['conditional_discount']) ? ' · com desconto condicional' : '' }}</span>
                                @if(!empty($termsV10['conditional_discount']))<span class="ecp-sub">Sem aceite: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($finance['conditional_total'] ?? $termsV10['gross']) }}</span>@elseif(!empty($termsV10['discount_amount']))<span class="ecp-sub">Desconto: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($termsV10['discount_amount']) }}</span>@endif
                                @if($bundle)@foreach(($finance['components'] ?? []) as $component)<span class="ecp-sub">{{ $component['label'] }}: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($component['amount'] ?? null) }}</span>@endforeach @endif
                                @elseif($historical)<span class="ecp-chip ecp-chip-pending">{{ ($finance['one_time_state'] ?? '') === 'conflict' ? 'Valores divergentes' : 'Valor único pendente' }}</span>
                                @elseif(empty($nativeItems) && $once !== null)<div class="ecp-money">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($once) }}</div><span class="ecp-sub">Implantação e avulsos</span>
                                @else<span class="ecp-sub">Pagamento único</span>@endif
                            @elseif($quoteConflictV11 && count($declaredV11) === 1)
                                <div class="ecp-money">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($declaredV11[0]) }}<span class="ecp-sub" style="display:inline">/mês</span></div>
                                <span class="ecp-sub">Valor declarado no PDF</span>
                                @if(count($tableValuesV11) === 1)<span class="ecp-sub">Tabela-base: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($tableValuesV11[0]) }}</span>@endif
                                <span class="ecp-chip ecp-chip-pending">Conferir condição / valor</span>
                            @elseif($quoteConflictV11)
                                <span class="ecp-chip ecp-chip-pending">Valores a conferir</span>
                                @foreach($declaredV11 as $candidateV11)<span class="ecp-sub">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($candidateV11) }}</span>@endforeach
                            @elseif($monthly !== null)<div class="ecp-money">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($monthly) }}<span class="ecp-sub" style="display:inline">/mês</span></div>@if($historical && ($finance['billing_mode'] ?? '') === 'pre_fixed_reference')<span class="ecp-sub">Estimativa pré-fixada</span><span class="ecp-sub">Pós-fixada: conforme uso</span>@endif @if($state === 'previous_review')<span class="ecp-sub">Valor a conferir</span>@endif
                            @else<span class="ecp-chip ecp-chip-pending">{{ $state === 'conflict' ? 'Valores divergentes' : 'Mensalidade pendente' }}</span>@endif
                            @if($negotiated === null && !$documentReviewV3024 && !$reviewV24 && !$packageV12 && !$useV13Price)
                            @if(!$historical && count($nativeItems)>0)
                                @foreach($nativeItems as $nativeCode=>$nativeItem)
                                    @if(isset($nativeItem['implementation']) && (float)$nativeItem['implementation']>0)<span class="ecp-sub">Implantação ({{ $serviceNames[$nativeCode] ?? $nativeCode }}): {{ \App\Services\Proposals\HistoricalProposalReadModel::money($nativeItem['implementation']) }}</span>@endif
                                    @if($nativeCode === 'RETROATIVAS' && isset($nativeItem['one_time']))<span class="ecp-sub">Retroativas: {{ \App\Services\Proposals\HistoricalProposalReadModel::money($nativeItem['one_time']) }}</span>@endif
                                @endforeach
                            @elseif($once !== null && $svc !== ['RETROATIVAS'] && $state !== 'not_applicable')<div class="ecp-money" style="margin-top:3px">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($once) }}</div><span class="ecp-sub">{{ $percentV10 ? 'Desenvolvimento · pontual' : (!$historical ? 'Implantação e avulsos' : (($svc !== ['RETROATIVAS'] && $implantation !== null && $once == $implantation) ? ($conditionalImplantation ? 'Implantação condicional' : 'Implantação') : 'Valor do serviço / pontual')) }} @if(($finance['one_time_state'] ?? '') === 'previous_review')· a conferir @endif</span>@endif
                            @if($historical && $implantation !== null && ($bundle || $svc === ['RETROATIVAS'] || $once === null || $once != $implantation))<span class="ecp-sub">{{ $conditionalImplantation ? 'Implantação condicional: ' : 'Implantação: ' }}{{ \App\Services\Proposals\HistoricalProposalReadModel::money($implantation) }}</span>@endif
                            @endif
                            @if($negotiated === null && !$documentReviewV3024 && ($implantationV306['mode'] ?? '') === 'not_stated')<span class="ecp-sub">Sem implantação prevista</span>@endif
                        </td>
                        <td><span class="ecp-chip {{ $statusClass }}" data-proposal-display-status="{{ $effectiveV30 }}" @if($effectiveV30 === 'no_hubspot') data-crm-link-state="none" @endif>{{ $statusText }}</span>{{-- EC_INDIVIDUAL_DECISION_V3018 --}}@include('proposals.individual-row-v3018',['individualRow3018'=>$histProposal,'individualEffective3018'=>$effectiveV30])@include('proposals.crm-row-status-v309',['crmContext3012'=>$histCrmContexts3012[(int)$histProposal->id] ?? []])</td>
                        <td class="ecp-nowrap">{{ \App\Services\Proposals\HistoricalProposalReadModel::date($negotiated['issued_on'] ?? $reviewV24['issued_on'] ?? $histProposal->getAttribute('hist_issued_on') ?? $histProposal->issued_on ?? $dateV13) }}@if($documentReviewV3024 && $documentReviewV3024['issue_conflict'])<span class="ecp-sub">Capa; rodapé 25/03/2025</span>@endif@if(empty($reviewV24['issued_on']) && !$histProposal->getAttribute('hist_issued_on') && !$histProposal->issued_on && $histProposal->getAttribute('hist_year'))<span class="ecp-sub">Ano: {{ $histProposal->getAttribute('hist_year') }}</span>@endif</td>
                        <td class="ecp-action ecp-nowrap">@include('proposals.row-actions-v308',['actionProposal'=>$histProposal,'actionLinks'=>$histDealLinksV308[(int)$histProposal->id] ?? [],'actionArchived'=>$histData['status'] === 'archived','actionFilter'=>$histData['status']])</td>
                    </tr>
                @empty<tr><td colspan="8" class="ecp-empty">Nenhuma proposta encontrada.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        <div class="ecp-pagination">{{ $histPage->links() }}</div>
    </section>
</div>
