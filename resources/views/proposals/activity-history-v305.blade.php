{{-- EC_DETAIL_V3033 --}}
{{-- EC_PROPOSAL_ACTIVITY_V305 --}}
@php
    $activityV305 = \App\Services\Proposals\ProposalActivityV305::history($versionsV304->map(fn($version)=>(int)$version->id)->values()->all());
@endphp
<section class="ecp-panel" id="ec-activity-v305">
    <div class="ecp-head"><div><h2>Histórico de andamentos</h2><p class="ecp-sub">Registros comerciais salvos nesta proposta e em suas revisões. As observações abaixo são as evidências registradas, não uma confirmação automática de entrega de mensagens.</p></div><span class="ecp-chip">{{ count($activityV305) }} {{ count($activityV305)===1 ? 'registro' : 'registros' }}</span></div>
    <div class="ecp-block" tabindex="0" role="region" aria-label="Registros de andamento">
        @forelse($activityV305 as $entryV305)
            <div class="ecp-doc" style="display:block">
                <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><strong>{{ $entryV305['label'] }}</strong><span class="ecp-sub">{{ $entryV305['when'] }}</span></div>
                <span class="ecp-sub">{{ $entryV305['actor'] }} · {{ $entryV305['version'] }} @if($entryV305['version_id']!==(int)$proposal->id)· <a class="ecp-link" href="{{ route('proposals.show',$entryV305['version_id']) }}">Ver versão</a>@endif</span>
                @if($entryV305['evidence'] !== null)<p class="ecp-note ecp-spaced" style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $entryV305['evidence'] }}</p>@elseif($entryV305['deal'] !== null)<p class="ecp-sub">{{ $entryV305['deal'] }}@if($entryV305['deal_id'] && ctype_digit((string)$portal) && ctype_digit($entryV305['deal_id'])) · <a class="ecp-link" href="https://app.hubspot.com/contacts/{{ $portal }}/record/0-3/{{ $entryV305['deal_id'] }}" target="_blank" rel="noopener noreferrer">Abrir negócio no HubSpot ↗</a>@endif</p>@else<p class="ecp-sub">Nenhuma observação registrada neste evento.</p>@endif
                @if($entryV305['services'])<p class="ecp-sub">Serviços aceitos: {{ implode(', ',array_map(fn($code)=>$namesV304[$code] ?? $code,$entryV305['services'])) }}</p>@endif
            </div>
        @empty<p class="ecp-note">Nenhum andamento comercial registrado para esta proposta.</p>@endforelse
    </div>
</section>
