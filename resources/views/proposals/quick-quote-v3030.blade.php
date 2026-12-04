{{-- EC_QUICK_QUOTE_V3030 — no price arithmetic in the browser --}}
<style>
.ecp [data-quick-quote-v3030]{margin-bottom:16px;border:1px solid #b9ded5;background:#fff}
.ecp [data-quick-quote-v3030] summary{cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:12px;list-style:none}
.ecp [data-quick-quote-v3030] summary::-webkit-details-marker{display:none}
.ecp [data-quick-quote-v3030] summary .ec3030-arrow{font-size:19px;color:var(--teal)}
.ecp [data-quick-quote-v3030][open] summary .ec3030-arrow{transform:rotate(180deg)}
.ecp [data-quick-quote-v3030] .ec3030-layout{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:20px;margin-top:18px;align-items:start}
.ecp [data-quick-quote-v3030] .ec3030-services{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin:8px 0 14px}
.ecp [data-quick-quote-v3030] .ec3030-services .choice{margin:0;cursor:pointer;padding:12px}
.ecp [data-quick-quote-v3030] .choice:has(input:checked){background:var(--mint);border-color:#8acabb}
.ecp [data-quick-quote-v3030] .ec3030-fields{border:1px solid var(--line);border-radius:10px;margin:12px 0;padding:13px;min-width:0}
.ecp [data-quick-quote-v3030] .ec3030-fields legend{padding:0 6px;font-size:12px;font-weight:700;color:var(--ink)}
.ecp [data-quick-quote-v3030] .ec3030-result{background:var(--bg);padding:16px;border-radius:12px;border:1px solid var(--line);min-width:0}
.ecp [data-quick-quote-v3030] .ec3030-total{background:var(--mint);padding:15px;border-radius:10px;margin:12px 0}
.ecp [data-quick-quote-v3030] .ec3030-total strong{display:block;font-size:30px;color:var(--teal);font-variant-numeric:tabular-nums}
.ecp [data-quick-quote-v3030] .ec3030-line{display:flex;justify-content:space-between;gap:10px;padding:9px 0;border-bottom:1px solid var(--line)}
.ecp [data-quick-quote-v3030] [hidden]{display:none!important}
.ecp [data-quick-quote-v3030] .ec3030-error{margin:10px 0;color:#a23c2f;white-space:pre-line}
.ecp [data-quick-quote-v3030] .ec3030-result .table-wrap{margin-top:14px}
@media(max-width:1050px){.ecp [data-quick-quote-v3030] .ec3030-layout{grid-template-columns:1fr}}
@media(max-width:520px){.ecp [data-quick-quote-v3030] .ec3030-services{grid-template-columns:1fr}}
</style>
<details class="card" data-quick-quote-v3030>
    <summary><div><span class="eyebrow">SIMULAÇÃO RÁPIDA</span><h2>Calculadora comercial</h2><p class="sub">Consulte mensalidade, implantação e serviços avulsos sem criar proposta.</p></div><span class="btn primary">Simular valores <span class="ec3030-arrow" aria-hidden="true" style="color:inherit">⌄</span></span></summary>
    <div class="ec3030-layout">
        <form method="POST" action="{{ route('proposals.quick-quote-v3030') }}" data-ec3030-form>
            @csrf
            <h3>Serviços</h3>
            <div class="ec3030-services">
                @foreach(['LICENCIAMENTO'=>'Licenciamento','ACOMPANHAMENTO'=>'Acompanhamento','RETROATIVAS'=>'Consultas retroativas','DFE'=>'DF-e','NFSE'=>'NFS-e'] as $code3030=>$label3030)
                    <label class="choice"><input type="checkbox" name="service_codes[]" value="{{ $code3030 }}" @checked($code3030 === 'LICENCIAMENTO')><span>{{ $label3030 }}</span></label>
                @endforeach
            </div>
            <label>Data-base do preço<input type="date" name="price_date" required value="{{ $priceDate }}"></label>
            <fieldset class="ec3030-fields" data-services="LICENCIAMENTO ACOMPANHAMENTO"><legend>Licenciamento / Acompanhamento</legend><div class="formgrid">
                <label>Base informada<select name="recurring_basis"><option value="monthly">Média de notas por mês</option><option value="annual">Total dos últimos 12 meses</option></select></label>
                <label>Quantidade de notas<input name="recurring_quantity" type="number" min="1" max="100000000" step="1" placeholder="Ex.: 500" required></label>
                <small class="full">Total anual dividido por 12 e arredondado conforme a calculadora oficial.</small>
            </div></fieldset>
            <fieldset class="ec3030-fields" data-services="LICENCIAMENTO"><legend>Implantação do Licenciamento</legend>
                <label class="choice"><input type="checkbox" name="license_setup_waived" value="1"><span>Simular isenção da implantação (100%)</span></label><small>Condição somente para simulação. A emissão continua exigindo o motivo da isenção.</small>
            </fieldset>
            <fieldset class="ec3030-fields" data-services="ACOMPANHAMENTO RETROATIVAS" hidden><legend>Condição do Licenciamento</legend>
                <label>Cliente possui Licenciamento ativo?<select name="license_status"><option value="NAO_ATIVO">Não ativo</option><option value="ATIVO">Já está ativo</option></select></label><small>Se o Licenciamento estiver selecionado junto, será considerado no mesmo pedido.</small>
            </fieldset>
            <fieldset class="ec3030-fields" data-services="RETROATIVAS" hidden><legend>Consultas retroativas</legend><label>Total de notas do período<input name="retro_total" type="number" min="1" max="100000000" required step="1"></label></fieldset>
            <fieldset class="ec3030-fields" data-services="DFE" hidden><legend>DF-e</legend><div class="formgrid">
                <label>CNPJs monitorados<input name="dfe_cnpj_count" type="number" min="1" max="350" required step="1"></label>
                <label>Base informativa<select name="dfe_basis"><option value="monthly">Documentos por mês</option><option value="annual">Documentos por ano</option></select></label>
                <label class="full">Volume de documentos (opcional)<input name="dfe_quantity" type="number" min="0" max="100000000" step="1"></label><small class="full">O preço depende da faixa de CNPJs; o volume não multiplica o preço.</small>
            </div></fieldset>
            <fieldset class="ec3030-fields" data-services="NFSE" hidden><legend>NFS-e</legend><div class="formgrid">
                <label>CNPJs monitorados<input name="nfse_cnpj_count" type="number" min="1" max="100000" required step="1"></label>
                <label>Base informada<select name="nfse_basis"><option value="monthly">Média de notas por mês</option><option value="annual">Total dos últimos 12 meses</option></select></label>
                <label class="full">Quantidade de NFS-e<input name="nfse_quantity" type="number" min="1" max="100000000" required step="1"></label>
            </div></fieldset>
            <p class="ec3030-error" role="alert" data-error hidden></p>
            <div class="actions"><button class="btn primary" type="submit" data-submit>Calcular valores</button><button class="btn" type="reset">Limpar</button></div>
            <p class="sub" style="margin-top:8px">Não salva rascunho, não emite PDF, não consome número e não cria negócio no HubSpot.</p>
        </form>
        <aside class="ec3030-result" aria-live="polite">
            <h3>Investimento estimado</h3><p class="sub">Valores finais conforme tabelas aprovadas, reajustes e tributos.</p>
            <p class="help" data-placeholder style="margin-top:12px">Informe a quantidade e clique em Calcular valores.</p>
            <div data-result hidden>
                <div class="ec3030-total"><small>Mensalidade total</small><strong data-monthly>—</strong><small>por mês</small></div>
                <div class="ec3030-line"><span>Implantação</span><b data-implementation>—</b></div>
                <div class="ec3030-line"><span>Serviços avulsos</span><b data-one-time>—</b></div>
                <div class="ec3030-line"><strong>Total de pagamento único</strong><b data-total-one-time>—</b></div>
                <div class="table-wrap"><table><thead><tr><th>Serviço / base</th><th>Mensal</th><th>Implantação</th><th>Avulso</th></tr></thead><tbody data-items></tbody></table></div>
                <p class="sub" style="margin-top:12px" data-result-date></p><p class="sub" style="margin-top:6px">Simulação informativa. Não constitui proposta comercial nem aprovação de desconto.</p>
            </div>
        </aside>
    </div>
    <noscript><p class="help">Ative JavaScript para usar a calculadora nesta página.</p></noscript>
</details>
<script src="{{ asset('js/ec-proposal-quick-quote-v3030.js') }}" defer></script>
