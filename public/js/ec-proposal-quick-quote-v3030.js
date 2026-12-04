/* EC_QUICK_QUOTE_V3030: server is authoritative; no prices are calculated here. */
(() => {
    'use strict';
    const selector = '[data-quick-quote-v3030]';
    const currency = new Intl.NumberFormat('pt-BR', {style:'currency', currency:'BRL'});
    function boot(root) {
        if (root.dataset.booted3030) return;
        root.dataset.booted3030 = '1';
        const form = root.querySelector('[data-ec3030-form]');
        const node = key => root.querySelector(`[data-${key}]`);
        const boxes = [...form.querySelectorAll('[name="service_codes[]"]')];
        let request, version = 0;
        const chosen = () => boxes.filter(x => x.checked).map(x => x.value);
        const money = value => currency.format(Number(value));
        function update() {
            const selected = chosen();
            root.querySelectorAll('[data-services]').forEach(group => {
                const active = group.dataset.services.split(' ').some(code => selected.includes(code));
                group.hidden = !active;
                group.disabled = !active;
            });
            node('submit').disabled = !selected.length;
        }
        function clear(message) {
            ++version; request?.abort(); request = null;
            node('result').hidden = true; node('placeholder').hidden = false;
            node('placeholder').textContent = message;
            node('error').hidden = true; node('error').textContent = '';
            node('submit').textContent = 'Calcular valores'; update();
        }
        function td(text) { const cell = document.createElement('td'); cell.textContent = text; return cell; }
        function show(data) {
            node('monthly').textContent = money(data.monthly);
            node('implementation').textContent = money(data.implementation);
            node('one-time').textContent = money(data.one_time);
            node('total-one-time').textContent = money(data.total_one_time);
            const rows = data.items.map(item => {
                const tr = document.createElement('tr');
                const service = td(item.name); const sub = document.createElement('small'); sub.style.display = 'block'; sub.textContent = item.basis; service.append(sub);
                let setup = money(item.implementation);
                if (item.implementation_state === 'waived') setup = 'Isenta (' + money(item.implementation) + ')';
                if (item.implementation_state === 'not_priced') setup = 'Não definida';
                if (item.implementation_state === 'not_applicable') setup = '—';
                tr.append(service, td(item.service === 'RETROATIVAS' ? '—' : money(item.monthly)), td(setup), td(item.service === 'RETROATIVAS' ? money(item.one_time) : '—'));
                return tr;
            });
            node('items').replaceChildren(...rows);
            node('result-date').textContent = 'Data-base: ' + data.price_date.split('-').reverse().join('/') + '. Total de implantação inclui somente valores definidos nas tabelas oficiais.';
            node('result').hidden = false; node('placeholder').hidden = true;
        }
        form.addEventListener('input', () => clear('Dados alterados. Calcule novamente para atualizar os valores.'));
        form.addEventListener('change', update);
        form.addEventListener('reset', () => setTimeout(() => clear('Informe a quantidade e clique em Calcular valores.'), 0));
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!chosen().length || !form.reportValidity()) return;
            clear('Calculando pelas tabelas oficiais…');
            const current = ++version;
            request = new AbortController();
            const payload = Object.fromEntries(new FormData(form));
            payload.service_codes = chosen(); delete payload['service_codes[]'];
            const token = payload._token; delete payload._token;
            for (const key of Object.keys(payload)) if (payload[key] === '') delete payload[key];
            node('submit').disabled = true; node('submit').textContent = 'Calculando…';
            try {
                const response = await fetch(form.action, {method:'POST',credentials:'same-origin',signal:request.signal,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify(payload)});
                const data = await response.json().catch(() => null);
                if (current !== version || !root.isConnected) return;
                if (!response.ok || !data) {
                    const errors = data?.errors ? Object.values(data.errors).flat().join('\n') : '';
                    throw new Error(errors || (response.status === 419 ? 'Sessão expirada. Atualize a página.' : 'Não foi possível calcular. Confira os dados e as tabelas vigentes.'));
                }
                if (!Array.isArray(data.items) || typeof data.price_date !== 'string') throw new Error('Resposta de cálculo inválida.');
                show(data);
            } catch (error) {
                if (current !== version || error.name === 'AbortError' || !root.isConnected) return;
                node('error').textContent = error.message; node('error').hidden = false;
                node('placeholder').textContent = 'Revise os dados e tente novamente.';
            } finally {
                if (current === version && root.isConnected) { request = null; node('submit').textContent = 'Calcular valores'; update(); }
            }
        });
        update();
    }
    function init() { document.querySelectorAll(selector).forEach(boot); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true}); else init();
    document.addEventListener('livewire:navigated', init);
})();
