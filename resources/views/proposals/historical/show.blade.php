{{-- EC_DETAIL_V3033 --}}
{{-- EC_DETAIL_LAYOUT_V3022 --}}
{{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}
@php
    $histInfo = app(\App\Services\Proposals\HistoricalProposalReadModel::class)->details((int)$histProposal->id);
    $histDocs = \Illuminate\Support\Facades\DB::table('ec_proposal_documents')->where('proposal_id',$histProposal->id)->whereIn('kind',['historical_pdf','historical_original'])->orderBy('id')->get(['id','original_name','mime','bytes']);
    $histSvc = \App\Services\Proposals\HistoricalProposalReadModel::labels($histInfo?->services ?? $histProposal->service_codes);
    $histEvidence = json_decode($histInfo?->evidence ?? '{}',true) ?: [];
    $reviewV24 = ($histEvidence['review_v24']['version'] ?? null) === 24 ? $histEvidence['review_v24'] : (($histEvidence['review_v23']['version'] ?? null) === 23 ? $histEvidence['review_v23'] : (($histEvidence['review_v22']['version'] ?? null) === 22 ? $histEvidence['review_v22'] : (($histEvidence['review_v21']['version'] ?? null) === 21 ? $histEvidence['review_v21'] : (($histEvidence['review_v20']['version'] ?? null) === 20 ? $histEvidence['review_v20'] : (($histEvidence['review_v19']['version'] ?? null) === 19 ? $histEvidence['review_v19'] : (($histEvidence['review_v18']['version'] ?? null) === 18 ? $histEvidence['review_v18'] : (($histEvidence['review_v17']['version'] ?? null) === 17 ? $histEvidence['review_v17'] : (($histEvidence['review_v16']['version'] ?? null) === 16 ? $histEvidence['review_v16'] : (($histEvidence['review_v15']['version'] ?? null) === 15 ? $histEvidence['review_v15'] : (($histEvidence['review_v14']['version'] ?? null) === 14 ? $histEvidence['review_v14'] : []))))))))));
    // EC_DOCUMENT_REVIEW_V3015 — revisão documental precede a extração automática.
    $documentReviewV3015 = $histEvidence['document_review_v3015'] ?? [];
    if (($documentReviewV3015['version'] ?? null) === 3015) {
        if (is_array($documentReviewV3015['display'] ?? null)) {
            $reviewV24 = $documentReviewV3015['display'];
        } elseif ($reviewV24 && !empty($documentReviewV3015['issued_on'])) {
            $reviewV24['issued_on'] = $documentReviewV3015['issued_on'];
        }
    }
    $finance = $histEvidence['finance_v2'] ?? [];
    $reviewV13 = $histEvidence['review_v13'] ?? [];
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

    $billingV12 = $histEvidence['billing_v12'] ?? [];
    $packageV12 = in_array($billingV12['kind'] ?? '', ['annual_package','recurring_with_extra'], true);
    $identity = $histEvidence['identity_v3'] ?? [];
    $termsV10 = $finance['pricing_terms_v10'] ?? [];
    $percentV10 = ($termsV10['kind'] ?? '') === 'percentage_addon';
    $numberV10 = $histEvidence['finance_v10'] ?? [];
    $conditionalDiscountV10 = !empty($termsV10['conditional_discount']);
    $implantation = $finance['implantation_amount'] ?? null;
    $conditionalImplantation = ($finance['implantation_mode'] ?? '') === 'conditional';
    // EC_IMPLANTATION_V306
    $implantationV306 = $histEvidence['implantation_v306'] ?? [];
    if (($implantationV306['version'] ?? null) === 306) {
        $implantation = $implantationV306['amount'];
        $conditionalImplantation = $implantationV306['mode'] === 'conditional';
    }
    $singleFee = ($finance['calculation_mode'] ?? '') === 'single_fee';
    $preFixed = ($finance['billing_mode'] ?? '') === 'pre_fixed_reference';
    $annualLabel = isset($finance['reference_year']) ? ('Documentos em '.$finance['reference_year']) : (($finance['annual_basis'] ?? '') === 'projected' ? 'Projeção anual da precificação' : 'Documentos em 12 meses');
    $bundle = ($finance['billing_mode'] ?? '') === 'historical_bundle_one_time';
    $conditionalTotal = $finance['conditional_total'] ?? null;
    $formatBandMoney = static fn($v) => is_string($v) && preg_match('/^\d[\d.]*,\d{2}$/D',$v) === 1 ? 'R$ '.$v : ($v ?: '—');
    $bands = $finance['bands'] ?? [];
    $taxes = $finance['taxes'] ?? [];
    $conditions = $finance['conditions'] ?? [];
    if ($packageV12 && ($billingV12['kind'] ?? '') === 'annual_package' && isset($billingV12['payment_days'])) { $conditions['pagamento'] = 'Pagamento inicial único após assinatura e emissão da NFS-e, em '.$billingV12['payment_days'].' dias da emissão.'; }
    if (empty($conditions['pagamento']) && !empty($histEvidence['conditions_v4']['payment'])) { $conditions['pagamento'] = $histEvidence['conditions_v4']['payment']; }
    $serviceNames = ['LICENCIAMENTO'=>'Licenciamento','RETROATIVAS'=>'Retroativas','ACOMPANHAMENTO'=>'Acompanhamento','DFE'=>'DF-e','NFSE'=>'NFS-e'];
    $servicesText = implode(', ', array_map(fn($code) => $bundle && $code === 'ACOMPANHAMENTO' ? 'Acompanhamento retroativo' : ($serviceNames[$code] ?? $code), $histSvc));
    $title = $histInfo?->title ?: ($histDocs->first()?->original_name ?: 'Proposta histórica');
    // EC_CISBRA_COVER_V307
    if (!empty($implantationV306['cover_title'])) { $title = $implantationV306['cover_title']; }
    $formal = $histProposal->status === 'accepted';
    // EC_COMMERCIAL_STATUS_V30
    // EC_CRM_VISIBILITY_V3010
    // EC_CRM_DECISION_V309
    $crmMode309 = \App\Services\Proposals\ProposalCrmDecisionV309::detail((int)$histProposal->id)['mode'];
    $effectiveV30 = \App\Services\Proposals\ProposalCommercialStatusV30::displayEffective((int) $histProposal->id, (string) $histProposal->status);
    $crmAccepted = !$formal && $effectiveV30 === 'accepted';
    $priorCrmV29 = $crmMode309 === 'automatic' && !$crmAccepted && $effectiveV30 === 'imported' && $histInfo?->commercial_status === 'accepted_crm';
    $monthly = $histInfo?->monthly_amount;
    $auditV11 = $histEvidence['audit_v11'] ?? [];
    $monthlyAuditV11 = $auditV11['monthly'] ?? [];
    $issueAuditV11 = $auditV11['issue'] ?? [];
    $issueAuditV11 = $reviewV13['issue'] ?? $issueAuditV11;
    if ($verifiedV13) { $monthlyAuditV11 = []; }
    $useV13Price = !$packageV12 && !$percentV10 && (isset($priceV13['monthly']) || isset($priceV13['one_time']) || !empty($priceV13['components']) || (!empty($priceV13['evidence']) && $monthly === null && $histInfo?->one_time_amount === null));
    $issueDisplayV13 = $histInfo?->issued_on ?? $histProposal->issued_on ?? ($issueAuditV11['date'] ?? null);
    $issueTextV13 = $issueDisplayV13 ? \App\Services\Proposals\HistoricalProposalReadModel::date($issueDisplayV13) : (($issueAuditV11['state'] ?? '') === 'conflict' ? 'A confirmar: '.implode(' / ', array_map(fn($date) => \App\Services\Proposals\HistoricalProposalReadModel::date($date), $issueAuditV11['candidates'] ?? [])) : 'Não identificada');
    $quoteConflictV11 = in_array($monthlyAuditV11['state'] ?? '', ['declared_table_conflict','conflict','conditional_review','previous_review'], true);
    $declaredV11 = $monthlyAuditV11['declared_values'] ?? [];
    $displayDeclaredV11 = $quoteConflictV11 && count($declaredV11) === 1;
    $tableAuditV11 = $monthlyAuditV11['table'] ?? [];
    if ($quoteConflictV11 && !empty($tableAuditV11['bands'])) { $bands = $tableAuditV11['bands']; }
    $displayTableTotalV11 = $quoteConflictV11 && isset($tableAuditV11['table_total']) ? $tableAuditV11['table_total'] : ($finance['table_total'] ?? null);
    $displayTableQuantityV11 = $quoteConflictV11 && isset($tableAuditV11['table_quantity']) ? $tableAuditV11['table_quantity'] : ($finance['table_quantity'] ?? null);
    $preFixed = $preFixed || !empty($monthlyAuditV11['prefixed']);
    $once = $histInfo?->one_time_amount;
    $pointOnly = $bundle || $histSvc === ['RETROATIVAS'] || ($finance['monthly_state'] ?? '') === 'not_applicable';
    $monthlyText = $percentV10 ? ('+'.str_replace('.', ',', (string)($termsV10['percent'] ?? '')).'%') : ($monthly !== null ? \App\Services\Proposals\HistoricalProposalReadModel::money($monthly) : ($pointOnly ? 'Não se aplica' : 'Pendente'));
    if (!$pointOnly && !$percentV10 && $displayDeclaredV11) { $monthlyText = \App\Services\Proposals\HistoricalProposalReadModel::money($declaredV11[0]); }
    $onceText = $once !== null ? \App\Services\Proposals\HistoricalProposalReadModel::money($once) : 'Não identificado';
    if ($useV13Price && isset($priceV13['monthly'])) { $monthlyText = \App\Services\Proposals\HistoricalProposalReadModel::money($priceV13['monthly']); }
    if ($useV13Price && isset($priceV13['one_time'])) { $onceText = \App\Services\Proposals\HistoricalProposalReadModel::money($priceV13['one_time']); }

    // EC_DOCUMENT_REVIEW_V3016: correção documental pontual, não altera o vínculo CRM.
    $documentReviewV3016 = $histEvidence['document_review_v3016'] ?? [];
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

    // EC_DOCUMENT_REVIEW_V3021 — evidência dos originais, sem recálculo.
    $documentReviewV3021 = $histEvidence['document_review_v3021'] ?? [];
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
        $signatureV13['name'] = $documentReviewV3021['name'];
        $signatureV13['email'] = $documentReviewV3021['email'];
        $responsibilityV3016 = [];
        $conditions['pagamento'] = $documentReviewV3021['payment'];
        $conditions['validade'] = '30 dias a partir da emissão';
        if ($reviewV24) {
            $reviewV24['source_verification'] = trim(($reviewV24['source_verification'] ?? '').' '.$documentReviewV3021['detail_note']);
        }
    }

    // EC_DOCUMENT_REVIEW_V3024 — valores e condições do documento conferido.
    $documentReviewV3024 = $histEvidence['document_review_v3024'] ?? [];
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
        $histSvc = $dr3024['services'];
        $servicesText = $dr3024['scope'];
        $pointOnly = false;
        $percentV10 = false;
        $bundle = false;
        $displayDeclaredV11 = false;
        $quoteConflictV11 = false;
        $preFixed = $dr3024['monthly_label'] === 'Estimativa pré-fixada' || $dr3024['monthly_label'] === 'Mensalidade pré-fixada';
        $once = in_array($dr3024['implantation']['mode'], ['conditional','by_modality','not_stated'],true) ? null : $implantation;
        $onceText = $once !== null ? \App\Services\Proposals\HistoricalProposalReadModel::money($once) : 'Não se aplica / consultar condições';
        $issueTextV13 = \App\Services\Proposals\HistoricalProposalReadModel::date($dr3024['issued_on']);
        if ($dr3024['issue_conflict']) { $issueTextV13 .= ' (capa; rodapé 25/03/2025)'; }
        if ($dr3024['payment'] !== null) { $conditions['pagamento'] = $dr3024['payment']; }
        if ($dr3024['trial'] !== null) { $conditions['teste'] = $dr3024['trial']; }
    }

    $negotiated = \App\Services\Proposals\NegotiatedProposalTerms::read($histEvidence, $histInfo?->document_sha256);
    if ($negotiated !== null) {
        $title = $negotiated['title'];
        $reviewV24 = [];
        $implantationV306 = [];
        $numberV10 = [];
    }
@endphp
{{-- EC_INDIVIDUAL_DECISION_V3018 --}}
@include('proposals.historical.styles-v2')
@include('proposals.detail-styles-v3022')
@include('proposals.detail-style-v3033')
<div class="ecp-history ecp-detail-v3022 ecpd-v3033" data-detail-layout-v3033="historical" data-proposal-detail-v3022="historical">
    <div class="ecp-detail-top">
        <div class="ecpd-heading">
            <a class="ecp-link" href="{{ url('/propostas') }}">← Todas as propostas</a>
            <div class="ecpd-identity-v3033">
                <span class="ecpd-document-icon-v3033" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg></span>
                <div class="ecpd-title-copy-v3033">
                    <h1 class="ecp-detail-title">{{ str_replace('_',' ',(string)$title) }}</h1>
            <div class="ecpd-meta">@include('proposals.detail-status-v3022',['detailState3022'=>$effectiveV30,'detailLabel3022'=>($effectiveV30 === 'accepted' && $formal ? 'Aceita formalmente' : ($priorCrmV29 ? 'Aceite anterior · conferir anexo' : (\App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$effectiveV30] ?? $effectiveV30)))])<span class="ecpd-origin">Importada</span><span class="ecp-sub">{{ $negotiated['client'] ?? $reviewV24['client'] ?? $identity['client_legal_name'] ?? $histProposal->client_name }} @if(!empty($implantationV306['cover_number'])) · EC {{ $implantationV306['cover_number'] }} @elseif($reviewV24) · {{ $reviewV24['cover_number'] === 'Não informado' ? 'Sem numeração na capa' : 'EC '.$reviewV24['cover_number'] }} @elseif(!empty($numberV10['document_number'])) · EC {{ $numberV10['document_number'] }} @elseif($histInfo?->historic_number) · EC {{ $histInfo->historic_year }} / {{ $histInfo->historic_number }} @endif</span></div>
                </div>
            </div>
        </div>
        <div class="ecpd-actions">
            @if($histDocs->first())<a class="ecp-btn ecp-btn-primary" href="{{ route('proposals.document',[$histProposal,$histDocs->first()->id]) }}">Baixar documento original</a>@endif
        </div>
    </div>
    @include('proposals.detail-nav-v3022')
    <div class="ecpd-body">
        <div class="ecpd-main" id="ec-detail-overview">
    @if($negotiated !== null)
        @include('proposals.historical.negotiated-detail')
    @else
    {{-- EC_DOCUMENT_REVIEW_V3017: dados de referência do documento histórico, sem repricing. --}}
    @if(($histEvidence['document_review_v3017']['version'] ?? null) === 3017)
        <div class="ecp-note ecp-spaced"><strong>Referência documental:</strong> {{ $histEvidence['document_review_v3017']['detail_note'] }}</div>
    @endif
    @if(($documentReviewV3021['version'] ?? null) === 3021)
        <div class="ecp-note ecp-spaced"><strong>Conferência documental:</strong> {{ $documentReviewV3021['detail_note'] }}</div>
    @endif
    @if($documentReviewV3024)
        <div class="ecp-note ecp-spaced" data-document-review-v3024><strong>Conferência documental:</strong> {{ $documentReviewV3024['implantation']['note'] }} <span class="ecp-sub">{{ $documentReviewV3024['implantation']['source'] }} · valores históricos, sem alterar aceite ou vínculo.</span></div>
    @endif
    @if($reviewV24)
        @include('proposals.historical.review-detail-v24')
        @if($documentReviewV3024 && !empty($documentReviewV3024['price_bands']))
            <section class="ecp-panel" data-document-bands-v3024>
                <div class="ecp-head"><div><h2>Faixas históricas de mensalidade</h2><p class="ecp-sub">Valores declarados no documento original, sem recálculo pela tabela vigente.</p></div></div>
                <div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Faixa</th><th>Fixo</th><th>Por NF excedente</th><th>Quantidade</th><th>Valor declarado</th></tr></thead><tbody>
                @foreach($documentReviewV3024['price_bands'] as $band3024)
                    <tr><td>{{ number_format($band3024['min'],0,',','.') }} a {{ $band3024['max'] === null ? 'sem limite' : number_format($band3024['max'],0,',','.') }}</td><td>{{ $band3024['fixed'] === null ? '—' : \App\Services\Proposals\HistoricalProposalReadModel::money($band3024['fixed']) }}</td><td>{{ $band3024['rate'] === null ? '—' : \App\Services\Proposals\HistoricalProposalReadModel::money($band3024['rate']) }}</td><td>{{ $band3024['quantity'] === null ? '—' : number_format($band3024['quantity'],0,',','.') }}</td><td>{{ $band3024['amount'] === null ? '—' : \App\Services\Proposals\HistoricalProposalReadModel::money($band3024['amount']) }}</td></tr>
                @endforeach
                </tbody></table></div>
            </section>
        @endif
    @else
    @if($packageV12)
        @include('proposals.historical.billing-summary-v12')
    @elseif($useV13Price)
        @include('proposals.historical.review-summary-v13')
    @else
    <div class="ecp-summary">
        <div class="ecp-value ecp-value-main"><span class="ecp-label">{{ $percentV10 ? 'Adicional sobre mensalidade vigente' : ($pointOnly ? ($bundle ? 'Valor total dos serviços · pagamento único' : ($conditionalDiscountV10 ? 'Serviço · com desconto condicional' : 'Valor do serviço · pagamento único')) : ($displayDeclaredV11 ? 'Investimento mensal declarado' : ($preFixed ? 'Mensalidade pré-fixada' : 'Mensalidade final'))) }}</span><strong>{{ $pointOnly ? $onceText : $monthlyText }}@if(!$pointOnly && !$percentV10 && ($monthly !== null || $displayDeclaredV11))<span class="ecp-sub" style="display:inline">/mês</span>@endif</strong><span class="ecp-sub">{{ $displayDeclaredV11 ? 'Conforme texto do PDF · requer conferência' : ($percentV10 ? 'Percentual condicional, sem valor fixo em reais' : (($finance['monthly_state'] ?? '') === 'previous_review' || ($pointOnly && ($finance['one_time_state'] ?? '') === 'previous_review') ? 'Valor anterior — conferir original' : ($bundle && !empty($finance['bundle_estimated']) ? 'Valor estimado no documento' : 'Valor histórico do documento'))) }}</span></div>
        @if($percentV10)<div class="ecp-value"><span class="ecp-label">Desenvolvimento · pagamento único</span><strong>{{ $onceText }}</strong><span class="ecp-sub">Valor apresentado para entrega do projeto</span></div>
        @else<div class="ecp-value"><span class="ecp-label">{{ $conditionalImplantation ? 'Implantação condicional' : 'Implantação' }}</span><strong>{{ $implantation === null ? (($implantationV306['mode'] ?? '') === 'not_stated' ? 'Sem implantação prevista' : (($finance['implantation_state'] ?? '') === 'conflict' ? 'Valores divergentes' : 'Não informado')) : \App\Services\Proposals\HistoricalProposalReadModel::money($implantation) }}</strong><span class="ecp-sub">{{ $conditionalImplantation ? 'Cobrada somente na condição prevista no documento' : (($implantationV306['mode'] ?? '') === 'not_stated' ? 'Nenhum valor discriminado no PDF' : ($implantation !== null ? 'Conforme documento original' : 'Sem valor de implantação identificado no documento')) }}</span></div>@endif
        <div class="ecp-value"><span class="ecp-label">{{ $percentV10 ? 'Base da cobrança percentual' : ($pointOnly ? ($bundle ? 'Base das consultas retroativas' : 'Base total de documentos') : ($finance['base_label'] ?? 'Base mensal de referência')) }}</span><strong>{{ $percentV10 ? 'Mensalidade vigente' : (isset($finance['base_quantity']) && is_numeric($finance['base_quantity']) ? number_format((float)$finance['base_quantity'],0,',','.') : 'Não identificada') }}</strong><span class="ecp-sub">{{ $percentV10 ? 'Base em reais não informada no documento' : 'Documentos fiscais · conforme proposta' }}</span></div>
    </div>
    @if($pointOnly && $once === null)
        <div class="ecp-note ecp-warning">{{ ($finance['one_time_state'] ?? '') === 'conflict' ? 'Valores do serviço divergentes. Confira o original.' : 'Valor único ainda não identificado. Nenhuma mensalidade ou tarifa foi presumida.' }}</div>
    @endif
    @if(!$pointOnly && !$percentV10 && !$quoteConflictV11 && ($monthly === null || ($finance['monthly_state'] ?? '') === 'previous_review'))
        <div class="ecp-note ecp-warning">{{ ($finance['monthly_state'] ?? '') === 'conflict' ? 'Foram identificados valores mensais divergentes. Consulte as evidências e o documento original.' : (($finance['monthly_state'] ?? '') === 'previous_review' ? 'A mensalidade anterior foi preservada porque aparece no documento, mas a associação ao rótulo não pôde ser confirmada pela nova leitura.' : 'Mensalidade ainda não identificada com segurança. Consulte o documento original; nenhum preço foi estimado.') }}</div>
    @endif
    @if($quoteConflictV11 && !$pointOnly && !$percentV10)
        @include('proposals.historical.price-audit-v11')
    @endif
    @endif
    @if(($implantationV306['version'] ?? null) === 306)
        <div class="ecp-note ecp-spaced"><strong>Implantação:</strong> {{ $implantationV306['note'] }} <span class="ecp-sub">{{ $implantationV306['source'] }}</span></div>
    @endif
    @if($useV13Price) @include('proposals.historical.review-evidence-v13') @endif
    @if(($issueAuditV11['state'] ?? '') === 'explicit_with_other_dates')
        <div class="ecp-note">Emissão explicitamente indicada: {{ \App\Services\Proposals\HistoricalProposalReadModel::date($issueAuditV11['date']) }}. Outras datas no original: {{ implode(' / ',array_map(fn($date) => \App\Services\Proposals\HistoricalProposalReadModel::date($date),$issueAuditV11['candidates'] ?? [])) }}. Confira se houve revisão.</div>
    @endif
    @if(!empty($issueAuditV11['year_mismatch']))
        <div class="ecp-note">Ano da numeração: {{ $issueAuditV11['number_year'] }} · emissão indicada no documento: {{ \App\Services\Proposals\HistoricalProposalReadModel::date($issueAuditV11['date']) }}. Número histórico preservado.</div>
    @elseif(($issueAuditV11['state'] ?? '') === 'conflict')
        <div class="ecp-note ecp-warning">Datas de emissão diferentes no documento: {{ implode(' / ',array_map(fn($date) => \App\Services\Proposals\HistoricalProposalReadModel::date($date),$issueAuditV11['candidates'] ?? [])) }}. Confira o original.</div>
    @endif
    @if(!empty($finance['annual_reference_conflict']))
        <div class="ecp-note ecp-warning">O documento apresenta volumes anuais diferentes: {{ implode(' / ', array_map(fn($q) => number_format((float)$q,0,',','.'), $finance['annual_reference_conflict'])) }}. A projeção da seção de investimento é a base exibida, coerente com a tabela mensal. Conferir o original antes de usar em contrato.</div>
    @endif
    @if(!empty($numberV10['number_warning']))<div class="ecp-note ecp-warning">Número da capa: EC {{ $numberV10['number_warning']['document_number'] }} · número no arquivo: EC {{ $numberV10['number_warning']['filename_number'] }}. Original preservado, sem renumerar ou mesclar propostas.</div>@endif
    @if(!empty($reviewV13['warnings']))<details class="ecp-disclosure ecp-spaced"><summary>Conferência documental · {{ count($reviewV13['warnings']) }} observação(ões)</summary><div style="padding:8px 16px">@foreach($reviewV13['warnings'] as $warning)<p class="ecp-sub">{{ $warning }}</p>@endforeach</div></details>@endif
    <section class="ecp-panel" id="ec-detail-info">
        <div class="ecp-head"><div><h2>Informações da proposta</h2><p class="ecp-sub">Identificação comercial e emissão</p></div></div>
        <dl class="ecp-facts">
            @foreach([
              'Razão social'=>$identity['client_legal_name'] ?? $histProposal->client_name,
              'Nome no cadastro'=>$histProposal->client_name,
              'CNPJ'=>$histProposal->client_cnpj ?: 'Não identificado',
              'Contato do cliente'=>$identity['recipient_name'] ?? $histProposal->client_contact ?? 'Não identificado',
              'Número histórico'=>!empty($numberV10['document_number']) ? ('EC '.$numberV10['document_number'].' · conforme capa') : ($histInfo?->historic_number ? ('EC '.$histInfo->historic_year.' / '.$histInfo->historic_number) : 'Não identificado'),
              'Emissão'=>$issueTextV13,
              'Responsável pela proposta'=>$responsibilityV3016['name'] ?? $signatureV13['name'] ?? (!empty($reviewV13['suspect_customer_name']) ? 'A confirmar (nome anterior coincide com cliente)' : ($histInfo?->responsible_name ?: ($identity['responsible_name'] ?? ($histProposal->sales_responsible ?: 'Não identificado')))),
              'E-mail do responsável'=>$responsibilityV3016['email'] ?? $signatureV13['email'] ?? ($histInfo?->responsible_email ?: ($identity['responsible_email'] ?? 'Não identificado')),
              'Serviços'=>$servicesText ?: 'Não identificado',
              'E-mail do destinatário indicado'=>$histInfo?->recipient_email ?: ($identity['recipient_email'] ?? ($histProposal->client_email ?: 'Não identificado')),
              'Valor pontual adicional'=>$packageV12 ? \App\Services\Proposals\HistoricalProposalReadModel::money($billingV12['retroactive'] ?? $billingV12['historical_import'] ?? null) : (!$pointOnly && $once !== null && ($implantation === null || $once != $implantation) ? $onceText : 'Não identificado / não se aplica'),
              ($packageV12 ? 'Documentos em 12 meses' : ($pointOnly ? 'Documentos do período' : $annualLabel))=>$packageV12 ? (isset($billingV12['annual_quantity']) ? number_format((float)$billingV12['annual_quantity'],0,',','.') : 'Não identificado') : ($pointOnly ? (isset($finance['base_quantity']) ? number_format((float)$finance['base_quantity'],0,',','.') : 'Não identificado') : (isset($finance['annual_quantity']) ? number_format((float)$finance['annual_quantity'],0,',','.') : 'Não identificado')),
            ] as $label=>$value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
        @if(!empty($responsibilityV3016['name']))
            <p class="ecp-note ecp-spaced"><strong>Origem do responsável:</strong> {{ $responsibilityV3016['note'] }} {{ $responsibilityV3016['source'] }} <a class="ecp-link" href="{{ $responsibilityV3016['url'] }}" target="_blank" rel="noopener noreferrer">Consultar evidência original ↗</a></p>
        @endif
        <p class="ecp-note ecp-spaced">Contato e destinatário: capa da proposta. @if(!empty($responsibilityV3016['name']))Responsável comercial: identificado pela evidência documental indicada, sem presumir assinatura nominal no PDF.@else Responsável comercial: assinatura ou bloco comercial final.@endif Volumes: base informada no documento. O destinatário indicado não comprova envio efetivo.</p>
    </section>
    <section class="ecp-panel" id="ec-detail-calc">
        <div class="ecp-head"><div><h2>Memória de cálculo</h2><p class="ecp-sub">Valores extraídos do documento original. A tabela atual não foi aplicada.</p></div></div>
        @if($packageV12)
            @include('proposals.historical.billing-memory-v12')
        @elseif($useV13Price && !empty($priceV13['components']))
            @include('proposals.historical.review-components-v13')
        @else
        @if($preFixed)
            <div class="ecp-note" style="margin-bottom:12px"><strong>Modalidade pré-fixada:</strong> estimativa baseada no volume de referência do documento. A proposta também oferece a modalidade pós-fixada, com valor conforme utilização. Nenhuma modalidade foi presumida como contratada.</div>
        @endif
        @if($percentV10)
            @include('proposals.historical.commercial-terms-v10')
        @elseif($bundle && !empty($finance['components']))
            @include('proposals.historical.service-components-v9')
        @elseif(count($bands)>0)
            <div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Faixa</th><th>Mínimo</th><th>Máximo</th><th class="ecp-number">{{ (!empty($finance['legacy_table']) || ($quoteConflictV11 && !empty($tableAuditV11))) ? 'Investimento fixo' : 'Fixo líquido' }}</th><th class="ecp-number">{{ (!empty($finance['legacy_table']) || ($quoteConflictV11 && !empty($tableAuditV11))) ? 'Valor por NF excedente' : 'Líquido / NF' }}</th><th class="ecp-number">NFs aplicadas</th><th class="ecp-number">Subtotal</th></tr></thead><tbody>
                @foreach($bands as $band)
                    <tr><td>{{ $band['faixa'] ?? '—' }}</td><td>{{ $band['min'] ?? '—' }}</td><td>{{ $band['max'] ?? '—' }}</td><td class="ecp-number">{{ $formatBandMoney($band['fixo'] ?? null) }}</td><td class="ecp-number">{{ $formatBandMoney($band['unitario'] ?? null) }}</td><td class="ecp-number">{{ $band['quantidade'] ?? '—' }}</td><td class="ecp-number">{{ $formatBandMoney($band['subtotal'] ?? null) }}</td></tr>
                @endforeach
                @if($displayTableTotalV11 !== null)<tr><td colspan="5"><strong>{{ $preFixed ? 'Total da tabela-base pré-fixada' : 'Total indicado no documento' }}</strong></td><td class="ecp-number"><strong>{{ $displayTableQuantityV11 ?? '—' }}</strong></td><td class="ecp-number"><strong>{{ \App\Services\Proposals\HistoricalProposalReadModel::money($displayTableTotalV11) }}</strong></td></tr>@endif
            </tbody></table></div>
        @elseif($pointOnly && $singleFee && empty($termsV10))
            <div class="ecp-note">Modelo histórico de prestação de serviço com preço único. Não há tabela progressiva de faixas prevista no documento.</div>
            <div class="ecp-scroll ecp-spaced"><table class="ecp-table"><thead><tr><th>Componente</th><th>Condição</th><th class="ecp-number">Valor</th></tr></thead><tbody>
                <tr><td>Consultas retroativas</td><td>Pagamento único</td><td class="ecp-number"><strong>{{ $onceText }}</strong></td></tr>
                @if($implantation !== null)<tr><td>Implantação</td><td>{{ $conditionalImplantation ? 'Condicional · conforme proposta' : 'Conforme proposta' }}</td><td class="ecp-number">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($implantation) }}</td></tr>@endif
                @if($conditionalImplantation && $conditionalTotal !== null)<tr><td><strong>Total com implantação condicional</strong></td><td>Somente se a condição ocorrer</td><td class="ecp-number"><strong>{{ \App\Services\Proposals\HistoricalProposalReadModel::money($conditionalTotal) }}</strong></td></tr>@endif
            </tbody></table></div>
        @elseif(empty($termsV10))
            <p class="ecp-note">{{ !empty($finance['band_conflict']) ? 'O documento contém tabelas diferentes. Consulte o original para não misturar cenários.' : 'Faixas não estruturadas automaticamente neste documento. Os valores identificados permanecem no resumo e o original está disponível para conferência.' }}</p>
        @endif
        @if(!$percentV10 && ($termsV10['kind'] ?? '') === 'one_time')@include('proposals.historical.commercial-terms-v10')@endif
        @if(!empty($finance['legacy_table']))<p class="ecp-note ecp-spaced">Tabela histórica: os valores são os apresentados no documento; a composição tributária não foi presumida.</p>@endif
        @unless($percentV10 || !empty($termsV10) || $bundle || ($pointOnly && $singleFee))
        <div class="ecp-two ecp-spaced">
            <div class="ecp-value"><span class="ecp-label">{{ !empty($finance['legacy_table']) ? 'Implantação' : 'Valor líquido identificado' }}</span><strong>{{ \App\Services\Proposals\HistoricalProposalReadModel::money(!empty($finance['legacy_table']) ? $implantation : ($finance['net_amount'] ?? null)) }}</strong></div>
            <div class="ecp-value ecp-value-main"><span class="ecp-label">{{ $pointOnly ? 'Valor final do serviço' : ($preFixed ? 'Estimativa pré-fixada' : 'Mensalidade final') }}</span><strong>{{ $pointOnly ? $onceText : $monthlyText }}</strong></div>
        </div>
        @endunless
        @if($preFixed)
            <details class="ecp-disclosure ecp-spaced"><summary>Modalidade pós-fixada e exemplos (não somam ao valor principal)</summary>
                <div style="padding:12px 16px"><p class="ecp-sub">{{ $finance['post_fixed_terms'] ?? 'Valor conforme quantidade de documentos.' }}</p>
                    @foreach(($finance['illustrative_tables'] ?? []) as $scenario)
                        @if(isset($scenario['table_quantity'],$scenario['table_total']))
                            <div class="ecp-note ecp-spaced">{{ number_format((float)$scenario['table_quantity'],0,',','.') }} documentos · {{ \App\Services\Proposals\HistoricalProposalReadModel::money($scenario['table_total']) }} (exemplo, não valor contratado)</div>
                        @endif
                    @endforeach
                    <p class="ecp-sub ecp-spaced">As simulações completas permanecem no documento original.</p>
                </div>
            </details>
        @endif
        @if(count($taxes)>0)
            <div class="ecp-spaced"><h3 style="margin-bottom:10px">Composição tributária original</h3><div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Item</th><th class="ecp-number">Alíquota</th><th class="ecp-number">Valor</th></tr></thead><tbody>@foreach($taxes as $tax)<tr><td>{{ $tax['item'] ?? '—' }}</td><td class="ecp-number">{{ $tax['aliquota'] ?? '—' }}</td><td class="ecp-number">{{ $tax['valor'] ?? '—' }}</td></tr>@endforeach</tbody></table></div></div>
        @elseif(!empty($finance['tax_conflict']))<p class="ecp-note ecp-spaced">Composições tributárias divergentes. Consulte o original.</p>@endif
        @endif
    </section>
    <section class="ecp-panel" id="ec-detail-terms">
        <div class="ecp-head"><h2>Condições comerciais</h2></div>
        <dl class="ecp-facts">
            @foreach(['validade'=>'Validade','teste'=>'Período de teste','pagamento'=>'Pagamento','faturamento'=>'Faturamento','prazo'=>'Prazo de execução','periodo_consultado'=>'Período consultado','implantacao_condicional'=>'Condição da implantação','dependencia'=>'Dependência','condicao'=>'Condição essencial'] as $key=>$label)
                @if(!empty($conditions[$key]))<div><dt>{{ $label }}</dt><dd>{{ $conditions[$key] }}</dd></div>@endif
            @endforeach
        </dl>
        @if(empty($conditions))<p class="ecp-note">Condições não identificadas de forma estruturada. Consulte o original.</p>@endif
        @if(!empty($conditions['observacoes']))<div class="ecp-note ecp-spaced"><h3 style="margin-bottom:5px">Observações comerciais</h3>{{ $conditions['observacoes'] }}</div>@endif
    </section>
    @endif {{-- revisão documental V16; demais propostas usam o fluxo V13 --}}
    @endif {{-- condição negociada tem projeção documental própria --}}
    <section class="ecp-panel" id="ec-detail-docs">
        <div class="ecp-head"><h2>Documentos e versões</h2><span class="ecp-sub">Documentos originais · registro importado</span></div>
        @forelse($histDocs as $doc)
            <div class="ecp-doc"><div class="ecp-doc-name">{{ $doc->original_name }}<span class="ecp-sub">{{ str_ends_with(strtolower($doc->original_name),'.pdf') ? 'PDF' : 'Word' }} · {{ number_format((float)$doc->bytes / 1024,0,',','.') }} KB</span></div><a class="ecp-btn" href="{{ route('proposals.document',[$histProposal,$doc->id]) }}">Baixar documento</a></div>
        @empty<p class="ecp-note">Nenhum documento original localizado.</p>@endforelse
    </section>
        </div>
        <aside class="ecpd-side" aria-label="Vínculo e andamentos da proposta">
            <div class="ecpd-crm-group" id="ec-detail-crm">
                @include('proposals.historical.crm-v4')
                @include('proposals.commercial-evidence-v30',['attachmentProposalId'=>$histProposal->id])
            </div>
            @include('proposals.individual-decision-v3018',['individualProposal3018'=>$histProposal])
            @include('proposals.activity-history-v305',['versionsV304'=>collect([$histProposal]),'proposal'=>$histProposal,'namesV304'=>$serviceNames,'portal'=>(string) config('services.hubspot.portal_id', '')])
        </aside>
        <section class="ecpd-management-v3033" aria-label="Auditoria e evidências">
    <details class="ecp-disclosure"><summary>Histórico auditável do cadastro</summary><div style="padding:0 16px 16px">
        @foreach($histProposal->events as $event)<p class="ecp-sub">{{ $event->event }} · {{ $event->created_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} @if($event->actor_id)· Usuário #{{ $event->actor_id }}@endif</p>@endforeach
    </div></details>
    <details class="ecp-disclosure">
        <summary>Evidências e texto extraído · conferência técnica</summary>
        <div style="padding:0 16px 16px;display:grid;gap:12px">
            @if(!empty($identity['previous_projection']))<div><h3>Identificação anterior substituída ou pendente</h3>@foreach(['responsible_name'=>'Responsável','responsible_email'=>'E-mail comercial','recipient_email'=>'Destinatário'] as $previousKey=>$previousLabel)@if(isset($identity['previous_projection'][$previousKey]))<p class="ecp-sub">{{ $previousLabel }}: {{ $identity['previous_projection'][$previousKey] }} (não confirmado pela nova leitura)</p>@endif @endforeach</div>@endif
            @if(!empty($histEvidence['leitura']))<p class="ecp-note ecp-warning">{{ $histEvidence['leitura'] }}</p>@endif
            @foreach(['monthly_evidence'=>'Mensalidade','one_time_evidence'=>'Implantação / valor pontual'] as $key=>$label)
                @php $ev = $finance[$key] ?? ($key === 'monthly_evidence' ? ($histEvidence['valores_mensais'] ?? []) : ($histEvidence['valores_pontuais'] ?? [])); @endphp
                @if(count($ev)>0)<div><h3>{{ $label }}</h3>@foreach($ev as $candidate)<p class="ecp-sub">{{ $candidate['trecho'] ?? '' }}</p>@endforeach</div>@endif
            @endforeach
            @if($histInfo?->calculation)<pre class="ecp-raw">{{ $histInfo->calculation }}</pre>@else<p class="ecp-sub">Sem trecho extraído.</p>@endif
        </div>
    </details>
        </section>
    </div>
</div>
