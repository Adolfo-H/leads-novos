{{-- Reviewed negotiated terms. Preserve original document, CRM and formal status. --}}
@php
    $agreementMoney = static fn (int $cents): string => \App\Services\Proposals\NegotiatedProposalTerms::money($cents);
    $agreementMonth = static fn (string $month): string => \App\Services\Proposals\NegotiatedProposalTerms::month($month);
    $agreementDate = static fn (string $date): string => \App\Services\Proposals\HistoricalProposalReadModel::date($date);
@endphp
<div class="ecp-note" data-negotiated-agreement="v1"><strong>Condição comercial negociada · {{ $negotiated['revision_label'] }}</strong><br>Valores finais conferidos no PDF original. A tabela de preços vigente não foi aplicada. O cronograma não comprova faturamento, recebimento ou aceite.</div>
<div class="ecp-summary">
    <div class="ecp-value ecp-value-main"><span class="ecp-label">Mensalidade final negociada</span><strong>{{ $agreementMoney($negotiated['monthly_cents']) }}</strong><span class="ecp-sub">Preço final por competência mensal</span></div>
    <div class="ecp-value"><span class="ecp-label">Implantação única</span><strong>{{ $negotiated['setup_cents'] === null ? 'Não prevista no fluxo' : $agreementMoney($negotiated['setup_cents']) }}</strong><span class="ecp-sub">Separada da mensalidade</span></div>
    <div class="ecp-value"><span class="ecp-label">Total do fluxo documentado</span><strong>{{ $agreementMoney($negotiated['total_cents']) }}</strong><span class="ecp-sub">Até {{ $agreementMonth($negotiated['last_monthly']) }} · não é valor anualizado</span></div>
</div>
<section class="ecp-panel" id="ec-detail-info">
    <div class="ecp-head"><div><h2>Informações da proposta</h2><p class="ecp-sub">Identificação conforme o documento conferido</p></div></div>
    <dl class="ecp-facts">
        <div><dt>Razão social no PDF</dt><dd>{{ $negotiated['client'] }}</dd></div>
        <div><dt>Nome no cadastro</dt><dd>{{ $histProposal->client_name }}</dd></div>
        <div><dt>CNPJ do cliente</dt><dd>{{ $histProposal->client_cnpj ?: 'Não identificado no cadastro' }}</dd></div>
        <div><dt>Contato do cliente</dt><dd>{{ $negotiated['contact'] }}<span class="ecp-sub">{{ $negotiated['recipient_email'] }}</span></dd></div>
        <div><dt>Número histórico</dt><dd>EC {{ $negotiated['historic_year'] }} / {{ $negotiated['historic_number'] }} · {{ $negotiated['revision_label'] }}</dd></div>
        <div><dt>Emissão da revisão</dt><dd>{{ $agreementDate($negotiated['issued_on']) }}</dd></div>
        <div><dt>Responsável pela proposta</dt><dd>{{ $negotiated['responsible_name'] }}<span class="ecp-sub">{{ $negotiated['responsible_email'] }}</span></dd></div>
        <div><dt>Serviço</dt><dd>{{ $serviceNames[$negotiated['service']] ?? $negotiated['service'] }}</dd></div>
        <div><dt>Abrangência</dt><dd>{{ $negotiated['scope'] }}</dd></div>
    </dl>
</section>
<section class="ecp-panel" id="ec-detail-calc">
    <div class="ecp-head"><div><h2>Valores e base documental</h2><p class="ecp-sub">Condição negociada, sem recálculo pela tabela comercial.</p></div></div>
    <dl class="ecp-facts">
        <div><dt>Documentos em 12 meses</dt><dd>{{ number_format($negotiated['annual_quantity'], 0, ',', '.') }}</dd></div>
        <div><dt>Base mensal de referência</dt><dd>{{ number_format($negotiated['monthly_quantity'], 0, ',', '.') }} NFs</dd></div>
        <div><dt>Período de referência dos documentos</dt><dd>{{ $agreementDate($negotiated['reference_from']) }} a {{ $agreementDate($negotiated['reference_to']) }}</dd></div>
        <div><dt>Primeira competência mensal</dt><dd>{{ $agreementMonth($negotiated['first_monthly']) }}</dd></div>
        <div><dt>Última competência mensal documentada</dt><dd>{{ $agreementMonth($negotiated['last_monthly']) }}</dd></div>
    </dl>
    <p class="ecp-note ecp-spaced"><strong>Tratamento tributário:</strong> {{ $negotiated['tax_note'] }}</p>
</section>
<section class="ecp-panel" id="ec-detail-terms">
    <div class="ecp-head"><div><h2>Condições comerciais e fluxo de pagamento</h2><p class="ecp-sub">Competência e mês de pagamento são informações distintas.</p></div></div>
    <div class="ecp-scroll">
        <table class="ecp-table" data-negotiated-schedule="v1">
            <thead><tr><th>Competência</th><th>Natureza</th><th>Mês de pagamento previsto</th><th class="ecp-number">Valor final</th></tr></thead>
            <tbody>
                @foreach($negotiated['schedule'] as $agreementRow)
                    <tr><td>{{ $agreementMonth($agreementRow['competence']) }}</td><td>{{ $agreementRow['kind'] === 'implantation' ? 'Implantação única' : 'Mensalidade' }}</td><td>{{ $agreementMonth($agreementRow['payment_month']) }}</td><td class="ecp-number">{{ $agreementMoney($agreementRow['cents']) }}</td></tr>
                @endforeach
                <tr><td colspan="3"><strong>Total do fluxo</strong></td><td class="ecp-number"><strong>{{ $agreementMoney($negotiated['total_cents']) }}</strong></td></tr>
            </tbody>
        </table>
    </div>
    <h3 class="ecp-spaced">Consolidado por mês de pagamento</h3>
    <div class="ecp-scroll ecp-spaced">
        <table class="ecp-table"><thead><tr><th>Pagamento previsto</th><th class="ecp-number">Valor consolidado</th></tr></thead><tbody>
            @foreach($negotiated['payment_totals'] as $agreementPaymentMonth => $agreementPaymentCents)
                <tr><td>{{ $agreementMonth($agreementPaymentMonth) }}</td><td class="ecp-number">{{ $agreementMoney($agreementPaymentCents) }}</td></tr>
            @endforeach
        </tbody></table>
    </div>
    <p class="ecp-note ecp-spaced"><strong>Pagamento:</strong> {{ $negotiated['payment_note'] }}</p>
    <dl class="ecp-facts ecp-spaced">
        <div><dt>Prazo padrão</dt><dd>{{ $negotiated['payment_days'] }} dias corridos após a emissão da NFS-e, salvo data diversa acordada.</dd></div>
        <div><dt>Validade da proposta</dt><dd>{{ $negotiated['validity_days'] }} dias a partir da emissão.</dd></div>
    </dl>
    <p class="ecp-note ecp-spaced">{{ $negotiated['after_note'] }}</p>
    <p class="ecp-note ecp-spaced">{{ $negotiated['dependency_note'] }}</p>
    @if($negotiated['prior_documents'] !== [])
        <details class="ecp-disclosure ecp-spaced"><summary>Documentos anteriores de referência</summary><div style="padding:0 16px 16px">
            @foreach($negotiated['prior_documents'] as $agreementReference)
                <p class="ecp-sub">{{ $agreementReference }}</p>
            @endforeach
            <p class="ecp-sub">Referências documentais; não substitui, mescla ou renumera os registros originais.</p>
        </div></details>
    @endif
</section>
