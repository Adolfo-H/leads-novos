{{-- EC_CRM_CONFIRMATION_V3012 --}}
<div class="ecp-row-actions-v308" data-proposal-actions-v308>
    <a class="ecp-link link" href="{{ route('proposals.show', $actionProposal) }}">Ver detalhes</a>
    @if(count($actionLinks) === 1)
        <a class="ecp-action-icon-v308 ecp-hubspot-v308" href="{{ $actionLinks[0]['url'] }}" target="_blank" rel="noopener noreferrer" title="{{ ($actionLinks[0]['source'] ?? '') === 'Vínculo confirmado pelo gestor' ? 'Abrir negócio confirmado no HubSpot' : 'Conferir negócio no HubSpot · vínculo pendente' }} — {{ $actionLinks[0]['name'] }}" aria-label="Conferir negócio no HubSpot — {{ $actionLinks[0]['name'] }}">@include('proposals.hubspot-icon-v308')</a>
    @elseif(count($actionLinks) > 1)
        <details>
            <summary class="ecp-action-icon-v308 ecp-hubspot-v308" title="Conferir negócios candidatos no HubSpot" aria-label="Conferir negócios candidatos no HubSpot">@include('proposals.hubspot-icon-v308')</summary>
            <div class="ecp-action-panel-v308">
                @foreach($actionLinks as $actionLink)
                    <div><a href="{{ $actionLink['url'] }}" target="_blank" rel="noopener noreferrer">{{ $actionLink['name'] }}</a><small>{{ $actionLink['source'] }}</small></div>
                @endforeach
            </div>
        </details>
    @else
        <span class="ecp-action-icon-v308 ecp-hubspot-v308 ecp-disabled-v308" title="Sem negócio vinculado" aria-label="Sem negócio vinculado" aria-disabled="true">@include('proposals.hubspot-icon-v308')</span>
    @endif
    @if(auth()->user() instanceof \App\Models\User && auth()->user()->isCommercialManager())
        <details>
            <summary class="ecp-action-icon-v308 {{ $actionArchived ? 'ecp-restore-v308' : 'ecp-remove-v308' }}" title="{{ $actionArchived ? 'Restaurar proposta' : 'Retirar proposta da lista' }}" aria-label="{{ $actionArchived ? 'Restaurar proposta' : 'Retirar proposta da lista' }}">
                @if($actionArchived)
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8m0-5v5h5"/><path d="m9 12 2 2 4-4"/></svg>
                @else
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8M9 12h6"/></svg>
                @endif
            </summary>
            <div class="ecp-action-panel-v308 {{ $actionArchived ? 'ecp-restore-v308' : 'ecp-remove-v308' }}">
                <small>{{ $actionArchived ? 'Volta à lista ativa, com a situação comercial preservada.' : 'Retira a proposta e suas revisões da lista ativa. PDFs e número permanecem preservados.' }}</small>
                <form method="POST" action="{{ route('proposals.list-archive-v308', $actionProposal) }}">
                    @csrf
                    <input type="hidden" name="operation" value="{{ $actionArchived ? 'restore' : 'archive' }}">
                    <input type="hidden" name="return_status" value="{{ $actionFilter }}">
                    <button type="submit">{{ $actionArchived ? 'Confirmar restauração' : 'Confirmar retirada' }}</button>
                </form>
            </div>
        </details>
    @endif
</div>
