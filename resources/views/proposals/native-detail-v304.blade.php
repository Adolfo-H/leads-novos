{{-- EC_DETAIL_V3033 --}}
{{-- EC_DETAIL_LAYOUT_V3022 --}}
{{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}
{{-- EC_REVISION_GROUP_V304: same design system as historical details, with native frozen values. --}}
@php
    $moneyV304 = static fn($value) => \App\Services\Proposals\HistoricalProposalReadModel::money($value);
    $dateV304 = static fn($value) => $value ? \App\Services\Proposals\HistoricalProposalReadModel::date($value) : 'Não informada';
    $qtyV304 = static fn($value) => is_numeric($value) ? number_format((float) $value,0,',','.') : 'Não informada';
    $namesV304 = ['LICENCIAMENTO'=>'Licenciamento','ACOMPANHAMENTO'=>'Acompanhamento','RETROATIVAS'=>'Consultas retroativas','DFE'=>'DF-e','NFSE'=>'NFS-e'];
    $codesV304 = (array) ($proposal->service_codes ?? []);
    $snapshotV304 = (array) ($proposal->price_snapshot ?? []);
    $itemsV304 = (array) ($snapshotV304['items'] ?? []);
    $numbersV304 = (array) ($proposal->proposal_numbers ?? []);
    $numberV304 = $numbersV304 ? 'EC '.implode(' / EC ', $numbersV304) : 'Sem numeração';
    $revisionV304 = (int) $proposal->revision;
    $revisionLabelV304 = $revisionV304 > 0 ? 'REV'.$revisionV304 : 'Original';
    $titleV304 = $numbersV304 ? 'Proposta '.$numberV304.($revisionV304 > 0 ? ' · '.$revisionLabelV304 : '') : 'Rascunho de proposta';
    $statusV304 = \App\Services\Proposals\ProposalCommercialStatusV30::displayEffective((int) $proposal->id, (string) $proposal->status);
    $statusLabelV304 = \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$statusV304] ?? $statusV304;
    $versionsV304 = \App\Services\Proposals\ProposalRevisionListV304::versions($proposal);
    $currentV304 = \App\Services\Proposals\ProposalRevisionListV304::current($proposal);
    $isCurrentV304 = (int) $currentV304->id === (int) $proposal->id;
    $pendingV304 = $versionsV304->first(fn($version) => $version->parent_id && (int)$version->revision > (int)$currentV304->revision && in_array($version->status,['draft','generating','generation_failed'],true));
    $canManage = auth()->user()?->isCommercialManager();
    $pdfsV304 = $proposal->documents->filter(fn($doc) => in_array($doc->kind,['proposal_pdf','consolidated_pdf','historical_pdf','historical_original'],true));
    $technicalV304 = $proposal->documents->reject(fn($doc) => in_array($doc->kind,['proposal_pdf','consolidated_pdf','historical_pdf','historical_original'],true));
    $mainPdfV304 = $pdfsV304->firstWhere('kind','consolidated_pdf') ?? $pdfsV304->first();
    $onlyRetroV304 = $codesV304 === ['RETROATIVAS'];
    $oneItemV304 = count($itemsV304) === 1 ? reset($itemsV304) : null;
    $quantityLabelV304 = match($codesV304[0] ?? '') { 'DFE'=>'CNPJs monitorados','NFSE'=>'Média mensal de NFS-e','RETROATIVAS'=>'Documentos do período',default=>'Base mensal de referência' };
    $salesEmailV304 = null;
    $configV304 = resource_path('proposals/official/03_CONFIGURACAO_GERAL_AGENTE.json');
    if ($proposal->sales_responsible && is_readable($configV304)) {
        $sourceV304 = json_decode((string)file_get_contents($configV304),true);
        $matchesV304 = [];
        foreach (($sourceV304['empresa_fornecedora']['contatos_exibidos'] ?? []) as $personV304) {
            if (mb_strtolower(trim((string)($personV304['nome'] ?? ''))) === mb_strtolower(trim((string)$proposal->sales_responsible))) {
                foreach (($personV304['emails'] ?? []) as $emailV304) {
                    if (is_string($emailV304) && filter_var($emailV304,FILTER_VALIDATE_EMAIL) && str_ends_with(mb_strtolower($emailV304),'@exportcontrol.com.br')) { $matchesV304[] = $emailV304; }
                }
            }
        }
        $matchesV304 = array_values(array_unique($matchesV304));
        if (count($matchesV304) === 1) { $salesEmailV304 = $matchesV304[0]; }
    }
@endphp
@include('proposals.historical.styles-v2')
@include('proposals.detail-styles-v3022')
@include('proposals.detail-style-v3033')
<div class="ecp-history ecp-detail-v3022 ecpd-v3033" data-detail-layout-v3033="native" data-ec-native-detail-v304 data-proposal-detail-v3022="native">
    <div class="ecp-detail-top">
        <div class="ecpd-heading">
            <a class="ecp-link" href="{{ route('proposals.index') }}">← Todas as propostas</a>
            <div class="ecpd-identity-v3033">
                <span class="ecpd-document-icon-v3033" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg></span>
                <div class="ecpd-title-copy-v3033">
                    <h1 class="ecp-detail-title">{{ $titleV304 }}</h1>
            <div class="ecpd-meta">@include('proposals.detail-status-v3022',['detailState3022'=>$statusV304,'detailLabel3022'=>$statusLabelV304])<span class="ecpd-origin">Criada no Prospector</span><span class="ecp-sub">{{ $proposal->client_name }} · {{ $revisionLabelV304 }}</span></div>
                </div>
            </div>
        </div>
        <div class="ecpd-actions">
            @if($canManage && in_array($proposal->status,['draft','generation_failed'],true))
                <a class="ecp-btn" href="#ecpd-issue-v3033">Ir para emissão</a>
            @elseif($canManage && in_array($proposal->status,['issued','sent','accepted','partially_accepted'],true))
                <a class="ecp-btn" href="#ecpd-register-v3033">Registrar andamento</a>
            @endif
            @if($mainPdfV304)<a class="ecp-btn ecp-btn-primary" href="{{ route('proposals.document',[$proposal,$mainPdfV304]) }}">Baixar documento {{ $revisionV304 > 0 ? 'da revisão' : 'original' }}</a>@endif
            @if($proposal->status==='draft')<a class="ecp-btn ecp-btn-primary" href="{{ route('proposals.edit',$proposal) }}">Editar rascunho</a>@endif
            @if(!$isCurrentV304)<a class="ecp-btn" href="{{ route('proposals.show',$currentV304) }}">Ver versão atual</a>@endif
            @if($canManage && $isCurrentV304 && in_array($proposal->status,['issued','sent','accepted','partially_accepted'],true))
                @if($pendingV304)<a class="ecp-btn" href="{{ route('proposals.show',$pendingV304) }}">Continuar revisão</a>@else<form method="POST" action="{{ route('proposals.revise',$proposal) }}">@csrf<button type="submit" class="ecp-btn">Criar revisão (mesmo número, REV)</button></form>@endif
            @endif
        </div>
    </div>
    @include('proposals.detail-nav-v3022')
    <div class="ecpd-body">
        <div class="ecpd-main" id="ec-detail-overview">
    @if(!$isCurrentV304)<div class="ecp-note ecp-warning">Você está consultando uma versão anterior ou uma revisão ainda não publicada. A lista geral representa a última versão emitida.</div>@endif
    <div class="ecp-summary ecpd-summary-v3033">
        <div class="ecp-value ecp-value-main"><span class="ecp-label">{{ $onlyRetroV304 ? 'Total pontual' : 'Mensalidade final' }}</span><strong>{{ $moneyV304($onlyRetroV304 ? $proposal->one_time_final : $proposal->monthly_final) }}@if(!$onlyRetroV304 && $proposal->monthly_final !== null)<span class="ecp-sub" style="display:inline">/mês</span>@endif</strong><span class="ecp-sub">{{ $proposal->status==='draft' ? 'Cotação do rascunho' : 'Valor da versão selecionada · com tributos' }}</span></div>
        <div class="ecp-value"><span class="ecp-label">{{ $onlyRetroV304 ? 'Implantação' : 'Implantação e avulsos' }}</span><strong>{{ $onlyRetroV304 ? (($oneItemV304['implementation_state'] ?? '')==='not_priced' ? 'Não definida' : $moneyV304($oneItemV304['implementation'] ?? null)) : ((count($itemsV304)===1 && ($oneItemV304['implementation_state'] ?? '')==='not_priced') ? 'Não definida' : $moneyV304($proposal->one_time_final)) }}</strong><span class="ecp-sub">{{ count($itemsV304)>1 ? 'Valores pontuais conhecidos; conferir por serviço' : 'Conforme memória desta versão' }}</span></div>
        <div class="ecp-value"><span class="ecp-label">{{ count($codesV304)>1 ? 'Serviços na proposta' : $quantityLabelV304 }}</span><strong>{{ count($codesV304)>1 ? count($codesV304) : $qtyV304($oneItemV304['quantity'] ?? null) }}</strong><span class="ecp-sub">Base da versão selecionada</span></div>
        <div class="ecp-value ecpd-state-value-v3033"><span class="ecp-label">Situação</span><strong>{{ $statusLabelV304 }}</strong><span class="ecp-sub">{{ $proposal->issued_on ? $dateV304($proposal->issued_on) : 'Sem emissão' }}</span></div>
    </div>
    <section class="ecp-panel" id="ec-detail-info">
        <div class="ecp-head"><div><h2>Informações da proposta</h2><p class="ecp-sub">Identificação comercial e emissão</p></div></div>
        <dl class="ecp-facts">
            @foreach(['Razão social'=>$proposal->client_name,'Nome no cadastro'=>$proposal->client_name,'CNPJ'=>$proposal->client_cnpj ?: 'Não informado','Contato do cliente'=>$proposal->client_contact ?: 'Não informado','Número da proposta'=>$numberV304,'Emissão'=>$dateV304($proposal->issued_on),'Responsável pela proposta'=>$proposal->sales_responsible ?: 'Não informado','E-mail do responsável (cadastro atual)'=>$salesEmailV304 ?: 'Não identificado','Serviços'=>implode(', ',array_map(fn($code)=>$namesV304[$code] ?? $code,$codesV304)),'E-mail do destinatário indicado'=>$proposal->client_email ?: 'Não informado','Versão'=>$revisionLabelV304,'Data-base da precificação'=>$dateV304($proposal->price_date)] as $label=>$value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
            @if(array_intersect($codesV304,['LICENCIAMENTO','ACOMPANHAMENTO']))<div><dt>Documentos em 12 meses</dt><dd>{{ $qtyV304($proposal->recurring_total) }}</dd></div><div><dt>Período de referência</dt><dd>{{ $dateV304($proposal->recurring_from) }} a {{ $dateV304($proposal->recurring_to) }}</dd></div>@endif
            @if(in_array('RETROATIVAS',$codesV304,true))<div><dt>Documentos retroativos</dt><dd>{{ $qtyV304($proposal->retro_total) }}</dd></div><div><dt>Período retroativo</dt><dd>{{ $dateV304($proposal->retro_from) }} a {{ $dateV304($proposal->retro_to) }}</dd></div>@endif
            @if(in_array('DFE',$codesV304,true))<div><dt>CNPJs DF-e</dt><dd>{{ $qtyV304($proposal->getAttribute('dfe_cnpj_count')) }}</dd></div><div><dt>Volume anual DF-e</dt><dd>{{ $qtyV304($proposal->getAttribute('dfe_total')) }}</dd></div>@endif
            @if(in_array('NFSE',$codesV304,true))<div><dt>CNPJs NFS-e</dt><dd>{{ $qtyV304($proposal->getAttribute('nfse_cnpj_count')) }}</dd></div><div><dt>Volume anual NFS-e</dt><dd>{{ $qtyV304($proposal->getAttribute('nfse_total')) }}</dd></div>@endif
        </dl>
    </section>
    <section class="ecp-panel" id="ec-detail-calc">
        <div class="ecp-head"><div><h2>Memória de cálculo</h2><p class="ecp-sub">Valores e faixas congelados nesta versão. A tabela atual não foi aplicada.</p></div></div>
        @forelse($itemsV304 as $codeV304=>$itemV304)
            <div class="ecp-block ecp-spaced">
                <h3>{{ $namesV304[$codeV304] ?? $codeV304 }}</h3>
                <dl class="ecp-facts">
                    @foreach(['Base de cálculo ('.($codeV304==='DFE'?'CNPJs':($codeV304==='RETROATIVAS'?'documentos do período':'documentos/mês')).')'=>$qtyV304($itemV304['quantity'] ?? null),'Valor líquido'=>$moneyV304($itemV304['net'] ?? null),'Tributos'=>$moneyV304($itemV304['tax_total'] ?? null),'Mensalidade'=>$codeV304==='RETROATIVAS'?'Não se aplica':$moneyV304($itemV304['monthly'] ?? null),'Implantação'=>($itemV304['implementation_state']??'')==='not_priced'?'Não definida na tabela':$moneyV304($itemV304['implementation'] ?? null),'Valor pontual do serviço'=>$codeV304==='RETROATIVAS'?$moneyV304($itemV304['one_time'] ?? null):'Não se aplica'] as $label=>$value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
                </dl>
                @if(!empty($itemV304['tiers']))<div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Faixa</th><th class="ecp-number">Qtd. aplicada</th><th class="ecp-number">Fixo líquido</th><th class="ecp-number">Unitário líquido</th><th class="ecp-number">Subtotal líquido</th></tr></thead><tbody>@foreach($itemV304['tiers'] as $tierV304)<tr @class(['ecpd-tier-applied-v3033' => is_numeric($tierV304['applied'] ?? null) && (float) $tierV304['applied'] > 0])><td>{{ $tierV304['min'] ?? '—' }}–{{ $tierV304['max'] ?? '∞' }}</td><td class="ecp-number">{{ $qtyV304($tierV304['applied'] ?? null) }}</td><td class="ecp-number">{{ $moneyV304($tierV304['fixed'] ?? null) }}</td><td class="ecp-number">{{ $moneyV304($tierV304['unit'] ?? null) }}</td><td class="ecp-number">{{ $moneyV304($tierV304['subtotal'] ?? null) }}</td></tr>@endforeach</tbody></table></div>@endif
                @if(!empty($itemV304['taxes']) && is_array($itemV304['taxes']))<dl class="ecp-facts">@foreach($itemV304['taxes'] as $taxV304=>$amountV304)<div><dt>{{ strtoupper((string)$taxV304) }}</dt><dd>{{ $moneyV304($amountV304) }}</dd></div>@endforeach</dl>@endif
            </div>
        @empty<p class="ecp-note">Ainda não existe cotação salva para esta versão.</p>@endforelse
    </section>
    <div class="ecpd-main-pair-v3033">
    <section class="ecp-panel" id="ec-detail-terms">
        <div class="ecp-head"><h2>Condições comerciais</h2></div>
        <dl class="ecp-facts"><div><dt>Pagamento</dt><dd>{{ $proposal->payment_days }} dias</dd></div><div><dt>Validade</dt><dd>{{ $proposal->validity_days }} dias</dd></div>@if(in_array('RETROATIVAS',$codesV304,true))<div><dt>Prazo retroativas</dt><dd>{{ $proposal->retro_deadline ?: 'A confirmar' }}</dd></div>@endif</dl>
        @if($proposal->notes)<p class="ecp-note ecp-spaced" style="white-space:pre-wrap">{{ $proposal->notes }}</p>@endif
    </section>
    <section class="ecp-panel" id="ec-detail-docs">
        <div class="ecp-head"><h2>Documentos e versões</h2><span class="ecp-sub">Documentos {{ $revisionV304 > 0 ? 'da revisão' : 'originais' }}</span></div>
        <div class="ecp-block">
            @forelse($pdfsV304 as $docV304)<div class="ecp-doc"><div class="ecp-doc-name">{{ $docV304->original_name }}<span class="ecp-sub">PDF · {{ $namesV304[$docV304->service] ?? ($docV304->service ?: 'Apresentação') }} · {{ number_format($docV304->bytes/1024,1,',','.') }} KB</span></div><a class="ecp-btn" href="{{ route('proposals.document',[$proposal,$docV304]) }}">Baixar PDF</a></div>@empty<p class="ecp-note">Nenhum PDF emitido nesta versão.</p>@endforelse
        </div>
        @if($technicalV304->isNotEmpty())<details class="ecp-disclosure ecp-spaced"><summary>Arquivos técnicos · {{ $technicalV304->count() }}</summary><div class="ecp-block" style="padding:12px">@foreach($technicalV304 as $docV304)<div class="ecp-doc"><span class="ecp-doc-name">{{ $docV304->original_name }}</span><a class="ecp-btn" href="{{ route('proposals.document',[$proposal,$docV304]) }}">Baixar</a></div>@endforeach</div></details>@endif
        @if($proposal->status==='generation_failed')<div class="ecp-note ecp-warning ecp-spaced">Falha ao gerar: {{ $proposal->issue_error }}. Os números reservados não serão reutilizados.</div>@endif
    </section>
    </div>
    <section class="ecp-panel" id="ec-versions-v304">
        <div class="ecp-head"><div><h2>Versões da proposta</h2><p class="ecp-sub">Mesmo número comercial. Cada PDF e situação pertencem à sua versão.</p></div></div>
        <div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Versão</th><th>Emissão</th><th>Mensalidade</th><th>Situação</th><th>Ações</th></tr></thead><tbody>
            @foreach($versionsV304 as $versionV304)
                @php($versionStatusV304 = \App\Services\Proposals\ProposalCommercialStatusV30::displayEffective((int)$versionV304->id,(string)$versionV304->status))
                <tr><td><strong>{{ (int)$versionV304->revision > 0 ? 'REV'.$versionV304->revision : 'Original' }}</strong>@if((int)$versionV304->id===(int)$currentV304->id)<span class="ecp-sub">Versão atual da lista</span>@endif</td><td>{{ $dateV304($versionV304->issued_on) }}</td><td>{{ $moneyV304($versionV304->monthly_final) }}</td><td>{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$versionStatusV304] ?? $versionStatusV304 }}</td><td>@if((int)$versionV304->id===(int)$proposal->id)<span class="ecp-sub">Em exibição</span>@else<a class="ecp-link" href="{{ route('proposals.show',$versionV304) }}">Ver detalhes e PDF</a>@endif</td></tr>
            @endforeach
        </tbody></table></div>
    </section>
        </div>
        <aside class="ecpd-side" aria-label="Vínculo e andamentos da proposta">
            <div class="ecpd-crm-group" id="ec-detail-crm">
    <section class="ecp-panel">
        {{-- EC_CRM_CONFIRMATION_V3012 --}}
        @php($crmNative3012 = \App\Services\Proposals\ProposalCrmLinkLabelV3011::context($proposal))
        <div class="ecp-head"><h2>Empresa e negócio · HubSpot</h2><span data-crm-link-state="{{ $crmNative3012['state'] }}" class="ecp-chip {{ $crmNative3012['state'] === 'linked' ? 'ecp-chip-accepted' : 'ecp-chip-pending' }}">{{ \App\Services\Proposals\ProposalCrmLinkLabelV3011::LABELS[$crmNative3012['state']] }}</span></div>
        <dl class="ecp-facts"><div><dt>Empresa no HubSpot</dt><dd>{{ $company?->name ?: 'Não vinculada' }}</dd>@if($company && ctype_digit($portal))<a class="ecp-link" target="_blank" rel="noopener noreferrer" href="https://app.hubspot.com/contacts/{{ $portal }}/record/0-2/{{ $company->hubspot_id }}">Abrir empresa no HubSpot ↗</a>@endif</div><div><dt>Negócio associado</dt><dd>{{-- EC_CRM_DECISION_V309 --}}{{ $crmNative3012['state'] === 'linked' ? ($crmNative3012['name'] ?: 'Negócio confirmado') : \App\Services\Proposals\ProposalCrmLinkLabelV3011::LABELS[$crmNative3012['state']] }}</dd>@if($crmNative3012['state'] === 'linked' && ctype_digit($portal))<a class="ecp-link" target="_blank" rel="noopener noreferrer" href="https://app.hubspot.com/contacts/{{ $portal }}/record/0-3/{{ $crmNative3012['external_id'] }}">Abrir negócio no HubSpot ↗</a>@endif</div><div><dt>Etapa atual no espelho</dt><dd>{{ $crmNative3012['state'] === 'linked' ? ($crmNative3012['stage'] ?: 'Não identificada') : 'A confirmar' }}</dd></div></dl>
        {{-- EC_PROPOSAL_ACTIVITY_V305 --}}
        @include('proposals.native-deal-link-v305')
        {{-- EC_INDIVIDUAL_DECISION_V3018 --}}
        @include('proposals.commercial-evidence-v30',['attachmentProposalId'=>$proposal->id])
    </section>
            </div>
            @include('proposals.individual-decision-v3018',['individualProposal3018'=>$proposal])
    @include('proposals.activity-history-v305')
    @include('proposals.onedrive-v3030')
        </aside>
        <section class="ecpd-management-v3033" aria-label="Gestão da proposta">
            @include('proposals.split-group-v3028')
            <div class="ecpd-ops-v3033">
                @include('proposals.crm-publication-v3027')
                @include('proposals.native-actions-v304')
            </div>
    <details class="ecp-disclosure"><summary>Histórico auditável desta versão</summary><div class="ecp-block" style="padding:12px">@foreach($proposal->events as $event)<div class="ecp-doc"><div><strong>{{ $event->event }}</strong><span class="ecp-sub">{{ $event->created_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span></div><span class="ecp-sub">{{ $event->actor_id ? 'Usuário #'.$event->actor_id : 'Sistema' }}</span></div>@endforeach</div></details>
        </section>
    </div>
</div>
