{{-- EC_DOCUMENT_REVIEW_V3024 --}}
{{-- EC_DETAIL_LAYOUT_V3022 --}}
@php $moneyV24 = static fn($v) => \App\Services\Proposals\HistoricalProposalReadModel::money($v); @endphp
<div class="ecp-summary" data-ec-history-review-v24>
    <div class="ecp-value ecp-value-main">
        <span class="ecp-label">{{ $reviewV24['principal_label'] }}</span>
        <strong>{{ isset($reviewV24['monthly_summary']) ? $moneyV24($reviewV24['monthly_summary']).'/mês' : (isset($reviewV24['summary']) ? $moneyV24($reviewV24['summary']) : ($reviewV24['principal'] !== null ? $moneyV24($reviewV24['principal']) : match($reviewV24['kind']) {'simulacoes'=>'Por volume','condicoes'=>'Por condição','divergencia'=>$reviewV24['principal_label'],'modalidades'=>'Por modalidade',default=>'Consultar cenários'})) }}</strong>
        <span class="ecp-sub">{{ $reviewV24['scope'] ?? 'Consultas retroativas · prestação de serviço pontual' }}</span>
    </div>
    <div class="ecp-value"><span class="ecp-label">{{ isset($reviewV24['setup_summary']) ? 'Implantação oferecida' : match($reviewV24['setup_mode']) { 'conditional'=>'Implantação condicional','additional'=>'Implantação adicional','by_modality'=>'Implantação por modalidade',default=>'Implantação' } }}</span><strong>{{ isset($reviewV24['setup_summary']) ? $moneyV24($reviewV24['setup_summary']) : (($reviewV24['setup_mode'] ?? '') === 'by_modality' ? 'Conforme modalidade' : ($reviewV24['setup_amount'] === null ? (($documentReviewV3024['implantation']['mode'] ?? '') === 'not_stated' ? 'Sem implantação prevista' : (str_starts_with($reviewV24['setup_note'], 'Sem implantação adicional') ? 'Sem cobrança adicional' : 'Não informada')) : $moneyV24($reviewV24['setup_amount']))) }}</strong><span class="ecp-sub">{{ $reviewV24['setup_note'] }}</span></div>
    <div class="ecp-value"><span class="ecp-label">{{ $reviewV24['base_label'] ?? 'Documentos do período' }}</span><strong>{{ $reviewV24['base_quantity'] !== null ? number_format((int)$reviewV24['base_quantity'],0,',','.') : 'Conforme volume' }}</strong><span class="ecp-sub">Base histórica informada no documento original</span></div>
</div>
<section class="ecp-panel" id="ec-detail-info">
    <div class="ecp-head"><div><h2>Informações da proposta</h2><p class="ecp-sub">Conferência direta do documento original · V{{ $reviewV24['version'] }}</p></div></div>
    <dl class="ecp-facts">
        @foreach(['Razão social'=>$reviewV24['client'],'Nome no cadastro'=>$histProposal->client_name,'CNPJ'=>$histProposal->client_cnpj ?: 'Não identificado','Contato do cliente'=>$reviewV24['contact'],'Número do arquivo'=>$reviewV24['filename_number'] === 'Não informado' ? 'Não informado' : 'EC '.$reviewV24['filename_number'],'Número da capa'=>$reviewV24['cover_number'] === 'Não informado' ? 'Não informado' : 'EC '.$reviewV24['cover_number'],'Emissão'=>\App\Services\Proposals\HistoricalProposalReadModel::date($reviewV24['issued_on']),'Responsável pela proposta'=>$reviewV24['signer'],'E-mail do responsável'=>$reviewV24['responsible_email'] ?? 'Consultar documento','Serviço'=>$reviewV24['scope'] ?? 'Consultas retroativas','E-mail do destinatário indicado'=>$histInfo?->recipient_email ?: ($identity['recipient_email'] ?? ($histProposal->client_email ?: 'Não identificado'))] as $label=>$value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
    @if(!empty($reviewV24['source_verification']))<p class="ecp-note ecp-spaced">{{ $reviewV24['source_verification'] }}</p>@endif
    <p class="ecp-note ecp-spaced">A numeração, a situação comercial, os documentos originais e os vínculos CRM permanecem como cadastrados. A identificação da capa e da assinatura é documental; não comprova aceite.</p>
</section>
<section class="ecp-panel" id="ec-detail-calc">
    <div class="ecp-head"><div><h2>Memória de cálculo · cenários da proposta</h2><p class="ecp-sub">Valores históricos conforme o documento original. Não se somam alternativas nem se usa a tabela atual.</p></div></div>
    <div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Cenário / condição</th><th>Documentos</th><th class="ecp-number">Serviço pontual</th><th class="ecp-number">Mensalidade</th><th class="ecp-number">Implantação neste cenário</th><th class="ecp-number">Desconto</th><th class="ecp-number">Total pontual na condição</th><th>Fonte</th></tr></thead><tbody>
        @foreach($reviewV24['scenarios'] as $scenario)
            <tr><td><strong>{{ $scenario['label'] }}</strong>@if(!empty($scenario['note']))<span class="ecp-sub">{{ $scenario['note'] }}</span>@endif</td><td>{{ $scenario['quantity'] !== null ? number_format((int)$scenario['quantity'],0,',','.') : '—' }}</td><td class="ecp-number">{{ $scenario['service'] !== null ? $moneyV24($scenario['service']) : '—' }}</td><td class="ecp-number">{{ isset($scenario['monthly']) ? $moneyV24($scenario['monthly']).'/mês' : '—' }}</td><td class="ecp-number">{{ $scenario['setup'] !== null ? $moneyV24($scenario['setup']) : '—' }}</td><td class="ecp-number">{{ isset($scenario['discount']) ? $moneyV24($scenario['discount']) : '—' }}</td><td class="ecp-number">{{ $scenario['total'] !== null ? $moneyV24($scenario['total']) : '—' }}@if(isset($scenario['computed_total']))<span class="ecp-sub">Calculado: {{ $moneyV24($scenario['computed_total']) }} · conferir diferença</span>@endif</td><td>{{ $scenario['locator'] ?? ('PDF, p. '.$scenario['page']) }}</td></tr>
        @endforeach
    </tbody></table></div>
    {{-- EC_DOCUMENT_REVIEW_V3015: memória histórica do serviço de baixa de XML, sem repricing. --}}
    @if(($reviewV24['version'] ?? null) === 3015 && !empty($reviewV24['tiers']))
        <h3 style="margin:16px 0 8px">Faixas de investimento do documento original</h3>
        <div class="ecp-scroll"><table class="ecp-table"><thead><tr><th>Faixa</th><th>Mínimo</th><th>Máximo</th><th class="ecp-number">Valor por NF</th><th class="ecp-number">NFs aplicadas</th><th class="ecp-number">Subtotal</th></tr></thead><tbody>
        @foreach($reviewV24['tiers'] as $tier)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $tier[0] }}</td><td>{{ $tier[1] }}</td><td class="ecp-number">R$ {{ $tier[2] }}</td><td class="ecp-number">{{ $tier[3] }}</td><td class="ecp-number">{{ $tier[4] === '—' ? '—' : 'R$ '.$tier[4] }}</td></tr>
        @endforeach
            <tr><td colspan="4"><strong>Total do serviço pontual</strong></td><td class="ecp-number"><strong>2.000</strong></td><td class="ecp-number"><strong>{{ $moneyV24($reviewV24['principal']) }}</strong></td></tr>
        </tbody></table></div>
        <p class="ecp-note ecp-spaced">Valores da proposta original, página 3. Armazenamento adicional opcional não incluído neste total.</p>
    @endif
    <div class="ecp-note ecp-spaced"><strong>Implantação:</strong> {{ $reviewV24['setup_note'] }} @if(($reviewV24['version'] ?? null) === 3015)Não presumir contratação do armazenamento opcional.@else Não presumir contratação do licenciamento nem somar modalidades alternativas.@endif</div>
    @if(!empty($reviewV24['preserved_amounts']))<div class="ecp-note ecp-warning ecp-spaced"><strong>Valores cadastrados anteriormente (preservados):</strong> {{ implode(' / ',array_map($moneyV24,$reviewV24['preserved_amounts'])) }}. Não foram usados para escolher uma condição comercial.</div>@endif
@if(!empty($reviewV24['preserved_monthly_amounts']))<div class="ecp-note ecp-warning ecp-spaced"><strong>Mensalidades anteriores preservadas:</strong> {{ implode(' / ',array_map($moneyV24,$reviewV24['preserved_monthly_amounts'])) }}. Não confirmam a modalidade contratada.</div>@endif
</section>
<section class="ecp-panel" id="ec-detail-terms">
    <div class="ecp-head"><h2>Condições comerciais e conferência</h2></div>
    <dl class="ecp-facts">
        @foreach($reviewV24['conditions'] as $label=>$value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
    </dl>
    @if(!empty($reviewV24['document_group']))<p class="ecp-note ecp-spaced">Há versões relacionadas no catálogo documental. Os registros permanecem separados; a relação não confirma aceite.</p>@endif
    @foreach($reviewV24['notes'] as $note)<div class="ecp-note ecp-spaced">{{ $note }}</div>@endforeach
    <details class="ecp-disclosure ecp-spaced"><summary>Documento conferido</summary><div style="padding:12px 16px"><p class="ecp-sub">{{ $reviewV24['filename'] }}</p>@foreach(($reviewV24['inventory_paths'] ?? []) as $sourcePath)<p class="ecp-sub" style="overflow-wrap:anywhere">Inventário: {{ $sourcePath }}</p>@endforeach<p class="ecp-sub" style="overflow-wrap:anywhere">SHA-256: {{ $reviewV24['sha256'] }}</p></div></details>
</section>
