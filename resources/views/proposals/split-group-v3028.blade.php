{{-- EC_DETAIL_V3033 --}}
{{-- EC_PROPOSAL_SPLIT_V3028 --}}
@if($proposal->origin !== 'imported' && $proposal->getAttribute('split_group_v3028'))
    @php
        $splitMembers3028 = \App\Models\EcProposal::query()->where('split_group_v3028', $proposal->getAttribute('split_group_v3028'))->whereNull('parent_id')->orderBy('id')->get();
    @endphp
    <section class="ecp-panel" id="ecpd-related-v3033" aria-label="Propostas do mesmo pedido">
        <div class="ecp-head"><h2>Propostas do mesmo pedido ({{ $splitMembers3028->count() }})</h2></div>
        <p class="ecp-sub">Cada serviço possui registro, número, PDF, valores, situação comercial e negócio próprios. Não são revisões. Se uma emissão ficar pendente, abra a respectiva proposta abaixo; não crie outro rascunho.</p>
        <div class="ecp-scroll ecp-spaced" tabindex="0" role="region" aria-label="Tabela de propostas relacionadas"><table class="ecp-table"><thead><tr><th>Serviço</th><th>Referência</th><th>Situação</th><th class="ecp-number">Mensalidade</th><th class="ecp-number">Implantação / avulsos</th><th></th></tr></thead><tbody>
        @foreach($splitMembers3028 as $splitMember3028)
            <tr><td>{{ implode(', ', (array) $splitMember3028->service_codes) }}</td><td>{{ $splitMember3028->proposal_numbers ? 'EC '.implode(' / EC ', (array) $splitMember3028->proposal_numbers) : 'Rascunho #'.$splitMember3028->id }}</td><td>{{ match($splitMember3028->status) {'draft'=>'Rascunho','issued'=>'Emitida','generation_failed'=>'Falha no PDF','generating'=>'Gerando','sent'=>'Enviada','accepted'=>'Aceita','declined'=>'Recusada',default=>$splitMember3028->status} }}</td><td class="ecp-number">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($splitMember3028->monthly_final) }}</td><td class="ecp-number">{{ \App\Services\Proposals\HistoricalProposalReadModel::money($splitMember3028->one_time_final) }}</td><td><a class="ecp-btn" href="{{ route('proposals.show', $splitMember3028) }}">Ver detalhes</a></td></tr>
        @endforeach
        </tbody></table></div>
        @if($proposal->getAttribute('related_license_v3028'))<p class="ecp-note ecp-spaced">Licenciamento previsto na proposta relacionada <a class="ecp-btn" href="{{ route('proposals.show', $proposal->getAttribute('related_license_v3028')) }}">#{{ $proposal->getAttribute('related_license_v3028') }}</a>. A relação não confirma contratação ou licença ativa.</p>@endif
    </section>
@elseif(\App\Services\Proposals\ProposalSplitV3028::needsSplit($proposal))
    <section class="ecp-panel"><div class="ecp-head"><h2>Emissão separada por serviço</h2></div><p class="ecp-sub">Ao confirmar a emissão, os {{ count((array) $proposal->service_codes) }} serviços serão separados em propostas independentes. Com publicação HubSpot habilitada e empresa vinculada, cada proposta terá um negócio próprio. A emissão de Licenciamento precede os serviços relacionados. O rascunho permanece combinado até a confirmação.</p></section>
@endif
