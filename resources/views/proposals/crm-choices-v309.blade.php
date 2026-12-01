@php($choices309 = \App\Services\Proposals\ProposalCrmDecisionV309::choices($choiceProposal309))
<datalist id="crm-company-options-v309">
    @foreach(collect($choices309)->unique('company_id') as $choice309)
        <option value="{{ $choice309['company_id'] }}">{{ $choice309['company_name'] }}</option>
    @endforeach
</datalist>
<datalist id="crm-deal-options-v309">
    @foreach(collect($choices309)->unique('deal_id') as $choice309)
        <option value="{{ $choice309['deal_id'] }}">{{ $choice309['deal_name'] }} · {{ $choice309['stage'] }}</option>
    @endforeach
</datalist>
@if($choices309 !== [])
    <details class="ecp-disclosure">
        <summary>Consultar empresas e negócios associados ({{ count($choices309) }})</summary>
        <div style="padding:0 12px 12px" class="ecp-scroll">
            <table class="ecp-table"><thead><tr><th>Empresa · ID externo</th><th>Negócio · ID externo</th><th>Etapa</th></tr></thead><tbody>
                @foreach($choices309 as $choice309)
                    <tr><td>{{ $choice309['company_name'] }}<span class="ecp-sub">{{ $choice309['company_id'] }}</span></td><td>{{ $choice309['deal_name'] }}<span class="ecp-sub">{{ $choice309['deal_id'] }}</span></td><td>{{ $choice309['stage'] }}</td></tr>
                @endforeach
            </tbody></table>
        </div>
    </details>
@endif
