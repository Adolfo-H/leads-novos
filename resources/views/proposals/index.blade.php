<x-proposals.shell title="Propostas Comerciais" subtitle="Crie, acompanhe e consulte todas as propostas, valores e documentos no mesmo lugar.">

{{-- EC_PROPOSAL_LIST_ACTIONS_V308 --}}
@include('proposals.row-actions-styles-v308')
@if(auth()->user() instanceof \App\Models\User && auth()->user()->isCommercialManager() && \Illuminate\Support\Facades\Schema::hasTable('ec_proposal_history_metadata'))
@include('proposals.historical.index')
@else
    @php($listDealLinksV308 = \App\Services\Proposals\ProposalListActionsV308::dealLinks($list->getCollection()))
    {{-- EC_CRM_CONFIRMATION_V3012 --}}
    @php($nativeCrmContexts3012 = \App\Services\Proposals\ProposalCrmLinkLabelV3011::contexts($list->getCollection()))

    <div class="rd04-kpi-summary" aria-label="Resumo de propostas">
        <div class="grid kpis rd04-kpi-primary">
            <div class="card kpi"><label>Propostas cadastradas</label><strong>{{ number_format($counts['total'],0,',','.') }}</strong><small>Não inclui as arquivadas</small></div>
            <div class="card kpi"><label>Rascunhos</label><strong>{{ number_format($counts['draft'],0,',','.') }}</strong><small>Em preparação</small></div>
            <div class="card kpi"><label>Aceitas</label><strong>{{ number_format($counts['accepted'],0,',','.') }}</strong><small>Aceite formal, individual ou indicado pelo negócio</small></div>
        </div>
        <details class="rd04-more-kpis" @if(in_array($status, ['issued', 'sent', 'declined', 'presented', 'waiting', 'discarded', 'no_hubspot'], true)) open @endif>
            <summary>Resumo completo <span>Outros indicadores comerciais</span></summary>
            <div class="grid kpis rd04-kpi-secondary">
        <div class="card kpi"><label>Emitidas / enviadas</label><strong>{{ number_format($counts['issued'],0,',','.') }}</strong><small>Documentos salvos</small></div>
        {{-- EC_COMMERCIAL_STATUS_V30 --}}
        @foreach(['declined','presented','waiting','discarded'] as $state)
            <a class="card kpi" href="{{ route('proposals.index',['status'=>$state]) }}"><label>{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$state] }}</label><strong>{{ number_format($counts[$state] ?? 0,0,',','.') }}</strong><small>Situação comercial</small></a>
        @endforeach
        {{-- EC_NO_HUBSPOT_KPI_V3013 --}}
        <a class="card kpi" href="{{ route('proposals.index',['status'=>'no_hubspot']) }}" @if($status === 'no_hubspot') aria-current="true" @endif><label>Sem negócio no HubSpot</label><strong>{{ number_format($counts['no_hubspot'],0,',','.') }}</strong><small>Ausência de negócio confirmada</small></a>
            </div>
        </details>
    </div>
    <section class="card">
        <div class="cardhead"><div><h2>{{ $status === 'archived' ? 'Propostas arquivadas' : ($status === 'no_hubspot' ? 'Propostas sem negócio no HubSpot' : 'Todas as propostas') }}</h2><small>Histórico preservado, sem recalcular valores antigos</small></div><div class="actions"><a href="{{ route('proposals.index',['status'=>'archived']) }}" class="btn">Arquivadas ({{ $counts['archived'] }})</a>@if($status === 'archived')<a href="{{ route('proposals.index') }}" class="btn">Voltar à lista ativa</a>@endif<a href="{{ route('proposals.import.page') }}" class="btn">Importar PDF antigo</a></div></div>
        <form method="get" action="{{ route('proposals.index') }}" class="filters">
            <label>Cliente, número ou código<input name="q" value="{{ $search }}" placeholder="Pesquisar proposta..."></label>
            <label>Serviço<select name="service"><option value="all">Todos</option>@foreach(\App\Services\Proposals\ProposalPricing::ALL as $code)<option value="{{ $code }}" @selected($service === $code)>{{ $code }}</option>@endforeach</select></label>
            <label>Situação<select name="status"><option value="all">Todas</option>@foreach(['draft'=>'Rascunho','issued'=>'Emitida','sent'=>'Enviada','accepted'=>'Aceita','accepted_review'=>'Aceites pelo negócio · revisar','partially_accepted'=>'Aceite parcial','declined'=>'Recusada','imported'=>'Importada','generation_failed'=>'Erro de PDF','presented'=>'Apresentada / em negociação','waiting'=>'Em espera','discarded'=>'Descartada','out_of_focus'=>'Fora de foco','archived'=>'Arquivadas','no_hubspot'=>'Sem negócio no HubSpot'] as $key=>$label)<option value="{{ $key }}" @selected($status===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Ano<input name="year" type="number" min="2020" max="2100" placeholder="Todos" value="{{ $year }}"></label>
            <button class="btn primary" type="submit">Buscar</button>
        </form>
        <div class="divider"></div>
        <div class="table-wrap"><table><thead><tr><th>Número / código</th><th>Cliente</th><th>Serviços</th><th>Mensalidade</th><th>Situação</th><th>Atualização</th><th>Ações</th></tr></thead><tbody>
        @forelse($list as $item)
            <tr>
                <td>{{ $item->proposal_numbers ? implode(' / ', (array) $item->proposal_numbers) : ($item->legacy_code ?: 'Rascunho #'.$item->id) }}{{-- EC_REVISION_GROUP_V304 --}}@if((int)$item->revision>0)<small style="display:block">REV{{ $item->revision }} · versão atual</small>@endif @if((int)$item->getAttribute('pending_revisions_v304')>0)<small style="display:block">Revisão em preparação</small>@endif</td>
                <td><a class="link" href="{{ route('proposals.show',$item) }}">{{ $item->client_name }}</a><small style="display:block">{{ $item->client_email ?: 'Responsável não informado' }}</small></td>
                <td>{{ implode(' + ', (array) ($item->service_codes ?? [])) }}</td>
                <td class="amount">{{ $item->monthly_final !== null ? 'R$ '.number_format((float)$item->monthly_final,2,',','.') : 'A calcular' }}</td>
                <td>{{-- EC_CRM_DECISION_V309 --}}{{-- EC_CRM_VISIBILITY_V3010 --}}@php($effectiveV30 = (string) $item->getAttribute('commercial_status_v30')){{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}<span class="tag {{ $effectiveV30 }}" data-proposal-display-status="{{ $effectiveV30 }}" @if($effectiveV30 === 'no_hubspot') data-crm-link-state="none" @endif>{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$effectiveV30] ?? $effectiveV30 }}</span>{{-- EC_INDIVIDUAL_DECISION_V3018 --}}@include('proposals.individual-row-v3018',['individualRow3018'=>$item,'individualEffective3018'=>$effectiveV30])@include('proposals.crm-row-status-v309',['crmContext3012'=>$nativeCrmContexts3012[(int)$item->id] ?? []])</td>
                <td>{{ $item->updated_at?->format('d/m/Y H:i') }}</td>
                <td>@include('proposals.row-actions-v308',['actionProposal'=>$item,'actionLinks'=>$listDealLinksV308[(int)$item->id] ?? [],'actionArchived'=>$status === 'archived','actionFilter'=>$status])</td>
            </tr>
        @empty <tr><td colspan="7"><div class="help">Nenhuma proposta encontrada. Crie um rascunho ou importe um documento antigo.</div></td></tr>
        @endforelse
        </tbody></table></div>
        <div class="pagination">@if($list->previousPageUrl())<a href="{{ $list->previousPageUrl() }}">Anterior</a>@endif<span class="active">{{ $list->currentPage() }} / {{ $list->lastPage() }}</span>@if($list->nextPageUrl())<a href="{{ $list->nextPageUrl() }}">Próxima</a>@endif</div>
    </section>

@endif
</x-proposals.shell>
