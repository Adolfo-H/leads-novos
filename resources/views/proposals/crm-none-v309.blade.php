{{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}
{{-- EC_CRM_VISIBILITY_V3010 --}}
@php($noneMode309 = \App\Services\Proposals\ProposalCrmDecisionV309::detail((int)$noneProposal309->id)['mode'])
@if($noneMode309 === 'none')
    <p class="ecp-note ecp-spaced"><strong>Sem negócio no HubSpot.</strong> A classificação anterior foi preservada apenas no histórico. Esta proposta aparece somente em Sem negócio no HubSpot nos indicadores de situação. Você pode vincular um negócio posteriormente pelo formulário acima.</p>
@else
    <details class="ecp-disclosure ecp-spaced">
        <summary>Sem negócio no HubSpot</summary>
        <form method="POST" action="{{ route('proposals.crm-none-v309',$noneProposal309) }}" style="display:grid;gap:10px;padding:0 16px 16px">
            @csrf
            <p class="ecp-sub">Use quando não existir negócio correspondente a esta proposta. O vínculo anterior, se houver, deixa de ser exibido como atual, mas permanece auditável. A proposta deixa os demais indicadores de situação e passa para Sem negócio no HubSpot. O total de propostas ativas não muda. Não arquiva nem exclui a proposta.</p>
            <label style="display:flex;align-items:flex-start;gap:8px"><input type="checkbox" name="confirm_no_deal" value="1" required>Confirmo que esta proposta não possui negócio correspondente no HubSpot.</label>
            <div><button class="ecp-btn" type="submit">Registrar sem negócio</button></div>
        </form>
    </details>
@endif
