<x-proposals.shell title="Situação comercial · anexos do HubSpot" subtitle="Conciliação por arquivo correspondente em todas as etapas comerciais. Nenhuma alteração no HubSpot.">
    @php($r = $report['reconciliation'] ?? [])
    <section class="card" style="margin-bottom:16px">
        <h2>Última conferência</h2><p class="sub">{{ $report['checked_at'] ?? '—' }} · {{ ($r['mode'] ?? '') === 'apply' ? 'Aplicada' : 'Simulação' }}</p>
        <div class="line"><span>Negócios consultados</span><b>{{ $report['eligible_deals'] ?? 0 }}</b></div>
        <div class="line"><span>Anexos conferidos / identificados</span><b>{{ $report['attachments_checked'] ?? 0 }} / {{ $report['attachments_found'] ?? 0 }}</b></div>
        <div class="line"><span>Propostas com documento correspondente</span><b>{{ count($r['classified'] ?? []) }}</b></div>
        <div class="line"><span>Negócios cobertos</span><b>{{ count($r['covered_deal_ids'] ?? []) }}</b></div>
        <p class="sub">SHA-256 idêntico ou todas as páginas com texto e imagem idênticos. Situação comercial não substitui aceite formal.</p>
        @if(!($report['complete'] ?? false))<p class="card warning">Leitura parcial: {{ count($report['errors'] ?? []) }} erros. Correspondências positivas integrais sem divergência conhecida; ausência de prova não significa recusa.</p>@endif
        <p class="sub">Atualizar pelo terminal: <code>./vendor/bin/sail php tools/proposals/reconcile_v30.php apply CONCILIAR_STATUS_V30</code></p>
    </section>
    <div class="grid kpis" style="margin-bottom:16px">
        @foreach(['accepted','declined','presented','waiting','discarded','out_of_focus'] as $state)
            <div class="card kpi"><label>{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$state] }}</label><strong>{{ $r['counts'][$state] ?? 0 }}</strong><small>Propostas conciliadas nesta leitura</small></div>
        @endforeach
    </div>
    <section class="card" style="margin-bottom:16px"><h2>Correspondências comprovadas</h2><div class="table-wrap"><table><thead><tr><th>Proposta</th><th>Situação</th><th>Negócio</th><th>Evidência</th></tr></thead><tbody>
        @forelse($r['classified'] ?? [] as $p)
            @foreach($p['attachments'] as $a)
                <tr><td><a class="link" href="{{ route('proposals.show',$p['proposal_id']) }}">#{{ $p['proposal_id'] }} · {{ $p['client_name'] }}</a></td><td>{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$p['state']] ?? $p['state'] }}</td><td>{{ $a['deal_name'] }} @if(ctype_digit((string)config('services.hubspot.portal_id')) && ctype_digit((string)$a['deal_id']))<a class="link" href="https://app.hubspot.com/contacts/{{ config('services.hubspot.portal_id') }}/record/0-3/{{ $a['deal_id'] }}" target="_blank" rel="noopener noreferrer">Abrir HubSpot</a>@endif</td><td>{{ $a['original_name'] }}<small style="display:block">{{ $a['method'] === 'sha256' ? 'SHA-256 idêntico' : 'Texto e imagem de todas as páginas idênticos' }} · anexo {{ $a['file_id'] }}</small></td></tr>
            @endforeach
        @empty<tr><td colspan="4">Nenhuma correspondência nesta leitura.</td></tr>@endforelse
    </tbody></table></div></section>
    @foreach(['pending'=>'Propostas pendentes / divergências','candidates'=>'Candidatos com texto igual (revisão manual)','conflicts'=>'Conflitos de correspondência','errors'=>'Erros de leitura','unmatched'=>'Anexos sem correspondência / negócios sem anexos','local_invalid'=>'Originais inconsistentes'] as $key=>$title)
        @php($items = $key === 'pending' ? ($r[$key] ?? []) : ($report[$key] ?? []))
        <section class="card" style="margin-bottom:12px"><details><summary class="link">{{ $title }} ({{ count($items) }})</summary><div class="table-wrap"><table><tbody>@foreach($items as $item)<tr><td>@if(isset($item['proposal_id']))<a href="{{ route('proposals.show',$item['proposal_id']) }}" class="link">Proposta #{{ $item['proposal_id'] }}</a> · @endif{{ $item['name'] ?? $item['client_name'] ?? $item['scope'] ?? '' }} {{ $item['reason'] ?? $item['error'] ?? '' }} @if(isset($item['deal_id']))· Negócio {{ $item['deal_id'] }} @endif @if(isset($item['file_id']))· Anexo {{ $item['file_id'] }} @endif @if(isset($item['proposal_ids']))· Propostas @foreach($item['proposal_ids'] as $id)<a class="link" href="{{ route('proposals.show',$id) }}">#{{ $id }}</a> @endforeach @endif</td></tr>@endforeach</tbody></table></div></details></section>
    @endforeach
    <a class="btn" href="{{ route('proposals.index') }}">Voltar às propostas</a>
</x-proposals.shell>
