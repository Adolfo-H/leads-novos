/* EC_PROPOSAL_CREATE_V3026 — interface only; authoritative prices stay in Laravel. */
(() => {
    'use strict';
    const selector = '[data-ec-proposal-create-v3026]';
    const number = new Intl.NumberFormat('pt-BR');
    const display = value => value === '' || value == null ? '—' : number.format(Number(value));

    function boot(root) {
        if (root.dataset.initialized === '1') return;
        root.dataset.initialized = '1';
        const form = root.querySelector('#ec26-form');
        const field = name => form.elements.namedItem(name);
        const node = name => root.querySelector(`[data-${name}]`);
        const search = root.querySelector('#ec26-company-search');
        const results = root.querySelector('#ec26-company-results');
        const status = node('company-status');
        const companyCard = node('company-card');
        const fiscal = node('company-fiscal');
        const dealSelect = field('hubspot_deal_id');
        const dealWrapper = node('deal-wrapper');
        const saveButtons = [...root.querySelectorAll('[data-save-draft]')];
        const checkboxes = [...form.querySelectorAll('input[name="service_codes[]"]')];
        let selectedName = node('company-label').textContent.trim();
        let searchTimer, searchRequest, detailRequest;
        let searchVersion = 0, detailVersion = 0, activeIndex = -1, options = [];
        let loading = false, submitted = false;
        let fiscalRoot = null;
        const normalizeCnpj = value => String(value || '').toUpperCase().replace(/[^A-Z0-9]/g, '');

        const text = (n, value) => { n.textContent = value == null ? '' : String(value); };
        const option = (value, label) => {
            const item = document.createElement('option');
            item.value = value;
            item.textContent = label;
            return item;
        };
        const selectedServices = () => checkboxes.filter(box => box.checked).map(box => box.value);
        function updateSave() {
            saveButtons.forEach(button => { button.disabled = loading || submitted; });
        }
        function setLoading(value) { loading = value; updateSave(); }
        function refreshClear() { node('company-clear').hidden = !search.value && !field('hubspot_company_id').value; }
        function closeResults() {
            results.hidden = true;
            search.setAttribute('aria-expanded', 'false');
            search.removeAttribute('aria-activedescendant');
            activeIndex = -1;
            [...results.querySelectorAll('[role="option"]')].forEach(item => item.setAttribute('aria-selected', 'false'));
        }
        function openResults() {
            results.hidden = false;
            search.setAttribute('aria-expanded', 'true');
        }
        function cancelSearch() {
            clearTimeout(searchTimer);
            searchVersion++;
            searchRequest?.abort();
            options = [];
            closeResults();
        }
        function resultMessage(message) {
            options = [];
            activeIndex = -1;
            search.removeAttribute('aria-activedescendant');
            const el = document.createElement('p');
            el.className = 'ec-create26-empty';
            el.textContent = message;
            results.replaceChildren(el);
            openResults();
        }
        function setActive(index) {
            if (!options.length) return;
            activeIndex = Math.max(0, Math.min(index, options.length - 1));
            const nodes = [...results.querySelectorAll('[role="option"]')];
            nodes.forEach((el, i) => el.setAttribute('aria-selected', String(i === activeIndex)));
            const active = nodes[activeIndex];
            search.setAttribute('aria-activedescendant', active.id);
            active.scrollIntoView({block: 'nearest'});
        }
        async function query(params, signal) {
            const url = new URL(root.dataset.companyUrl, window.location.href);
            for (const [key, value] of Object.entries(params)) url.searchParams.set(key, value);
            const response = await fetch(url, {signal, credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, cache: 'no-store'});
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            return response.json();
        }
        function renderResults(data) {
            options = Array.isArray(data.items) ? data.items : [];
            activeIndex = -1;
            search.removeAttribute('aria-activedescendant');
            if (!options.length) {
                resultMessage('Nenhuma empresa localizada. Tente outro nome ou preencha manualmente.');
                return;
            }
            const fragment = document.createDocumentFragment();
            options.forEach((company, index) => {
                const button = document.createElement('div');
                button.id = `ec26-company-option-${index}`;
                button.className = 'ec-create26-result';
                button.setAttribute('role', 'option');
                button.setAttribute('aria-selected', 'false');
                const title = document.createElement('b');
                title.textContent = company.name;
                const description = document.createElement('small');
                const parts = [company.legal_name !== company.name ? company.legal_name : '', [company.city, company.state].filter(Boolean).join(' / '), company.root ? `Raiz ${company.root}` : '', company.reference ? `HubSpot ${company.reference}` : ''].filter(Boolean);
                description.textContent = parts.join(' · ');
                button.append(title, description);
                button.addEventListener('pointerdown', event => event.preventDefault());
                button.addEventListener('click', () => selectCompany(company));
                fragment.append(button);
            });
            if (data.has_more) {
                const note = document.createElement('p');
                note.className = 'ec-create26-empty';
                note.textContent = 'Há mais resultados. Digite um nome mais específico.';
                fragment.append(note);
            }
            results.replaceChildren(fragment);
            openResults();
        }
        function scheduleSearch() {
            cancelSearch();
            if (loading) return;
            refreshClear();
            const term = search.value.trim();
            if (term.length < 2) {
                text(status, field('hubspot_company_id').value ? 'O vínculo atual será mantido até selecionar outra empresa ou remover o vínculo.' : 'Digite pelo menos duas letras para buscar no HubSpot.');
                return;
            }
            text(status, 'Buscando empresas no cadastro local…');
            const version = searchVersion;
            searchTimer = setTimeout(async () => {
                searchRequest = new AbortController();
                try {
                    const data = await query({q: term}, searchRequest.signal);
                    if (version !== searchVersion || !root.isConnected || document.activeElement !== search) return;
                    renderResults(data);
                    text(status, options.length ? 'Selecione a empresa correta na lista.' : 'Nenhum vínculo foi alterado. Você pode preencher manualmente.');
                } catch (error) {
                    if (error.name === 'AbortError' || version !== searchVersion) return;
                    if (document.activeElement === search) resultMessage('Busca indisponível. Tente novamente ou preencha os dados manualmente.');
                    text(status, 'Não foi possível consultar o cadastro agora.');
                }
            }, 260);
        }
        function setDeals(deals, previous = '') {
            const choices = Array.isArray(deals) ? deals : [];
            dealSelect.replaceChildren(option('', 'Sem negócio vinculado'));
            for (const deal of choices) {
                dealSelect.append(option(String(deal.id), [deal.name, deal.stage].filter(Boolean).join(' · ')));
            }
            if (previous && !choices.some(deal => String(deal.id) === String(previous))) {
                dealSelect.append(option(String(previous), 'Negócio anteriormente vinculado — conferir associação'));
            }
            dealSelect.value = previous || '';
            dealWrapper.hidden = !field('hubspot_company_id').value && !previous;
            text(node('deal-hint'), choices.length ? 'Escolha um negócio aberto se necessário; deixe vazio para criar na emissão.' : 'Nenhum negócio disponível. Poderá criar um novo ao emitir.');
        }
        function showIdentity(data) {
            selectedName = data.name || selectedName;
            text(node('company-label'), selectedName);
            text(node('company-source'), data.source || 'HubSpot vinculado');
            companyCard.hidden = false;
            fiscal.replaceChildren();
            const caption = document.createElement('b');
            caption.textContent = data.source || 'Cadastro HubSpot';
            const detail = document.createElement('p');
            detail.textContent = [data.fantasy_name ? `Fantasia: ${data.fantasy_name}` : '', [data.city, data.state].filter(Boolean).join(' / '), data.registration_status ? `Situação: ${data.registration_status}` : ''].filter(Boolean).join(' · ');
            const note = document.createElement('p');
            note.textContent = data.notice || 'Confira a razão social e o CNPJ.';
            fiscal.append(caption, detail, note);
            fiscal.hidden = false;
        }
        async function selectCompany(company) {
            cancelSearch();
            detailRequest?.abort();
            const version = ++detailVersion;
            detailRequest = new AbortController();
            const previous = field('hubspot_company_id').value;
            const previousDeal = dealSelect.value;
            // Não altera campos ou IDs até obter a resposta completa da seleção.
            search.value = company.name;
            search.readOnly = true;
            setLoading(true);
            text(status, 'Consultando razão social, CNPJ e negócios da empresa…');
            try {
                const data = await query({id: company.id}, detailRequest.signal);
                if (version !== detailVersion || !root.isConnected) return;
                if (String(data.id) !== String(company.id) || typeof data.client_name !== 'string') throw new Error('Resposta inválida');
                const switched = String(previous) !== String(data.id);
                field('hubspot_company_id').value = String(data.id);
                field('company_id').value = data.company_id || '';
                field('client_name').value = data.client_name;
                field('client_cnpj').value = data.client_cnpj || '';
                fiscalRoot = data.company_id && data.client_cnpj ? normalizeCnpj(data.client_cnpj).slice(0, 8) : null;
                // Contato, destinatário, observações e arquivo escolhido permanecem manuais.
                setDeals(data.deals, switched ? '' : previousDeal);
                showIdentity(data);
                search.value = selectedName;
                text(status, 'Empresa selecionada. Confira os dados fiscais e informe o contato e o e-mail.');
                updateSummary();
            } catch (error) {
                if (error.name === 'AbortError' || version !== detailVersion) return;
                search.value = selectedName || company.name;
                text(status, 'Não foi possível carregar a empresa. O vínculo e os dados anteriores foram mantidos. Tente novamente.');
            } finally {
                if (version === detailVersion) {
                    search.readOnly = false;
                    setLoading(false);
                    refreshClear();
                }
            }
        }
        function unlink() {
            cancelSearch();
            detailVersion++;
            detailRequest?.abort();
            search.readOnly = false;
            setLoading(false);
            field('hubspot_company_id').value = '';
            field('company_id').value = '';
            fiscalRoot = null;
            setDeals([], '');
            selectedName = '';
            search.value = '';
            companyCard.hidden = true;
            fiscal.hidden = true;
            text(status, 'Vínculo removido. Razão social, CNPJ e dados preenchidos foram mantidos para revisão manual.');
            refreshClear();
            search.focus();
            updateSummary();
        }
        async function restoreExisting() {
            const id = field('hubspot_company_id').value;
            const priorDeal = dealSelect.value;
            if (!id) { dealWrapper.hidden = !priorDeal; return; }
            const version = ++detailVersion;
            detailRequest = new AbortController();
            try {
                const data = await query({id}, detailRequest.signal);
                if (version !== detailVersion || !root.isConnected || field('hubspot_company_id').value !== id) return;
                if (String(data.id) !== id) return;
                // Editar/recarregar NÃO substitui dados já salvos ou valores restaurados por old().
                setDeals(data.deals, priorDeal);
                if (data.company_id && String(data.company_id) === field('company_id').value && data.client_cnpj) fiscalRoot = normalizeCnpj(data.client_cnpj).slice(0, 8);
                selectedName = data.name;
                if (document.activeElement !== search) search.value = selectedName;
                text(node('company-label'), selectedName);
                text(node('company-source'), 'Vínculo existente · dados do rascunho preservados');
                text(status, 'Empresa vinculada. Para atualizar os dados fiscais, selecione-a novamente.');
                refreshClear();
            } catch (error) {
                if (error.name !== 'AbortError' && version === detailVersion) text(status, 'Não foi possível atualizar as opções. O vínculo existente permanece salvo.');
            }
        }
        search.addEventListener('input', scheduleSearch);
        search.addEventListener('focus', () => { if (search.value.trim().length >= 2 && !loading) scheduleSearch(); });
        search.addEventListener('keydown', event => {
            if (event.key === 'Escape') { cancelSearch(); return; }
            if (event.key === 'ArrowDown' && options.length) { event.preventDefault(); openResults(); setActive(activeIndex + 1); }
            if (event.key === 'ArrowUp' && options.length) { event.preventDefault(); setActive(activeIndex <= 0 ? options.length - 1 : activeIndex - 1); }
            if (event.key === 'Enter') {
                event.preventDefault(); // Nunca salva um rascunho ao pressionar Enter na busca.
                if (!results.hidden && activeIndex >= 0 && options[activeIndex]) selectCompany(options[activeIndex]);
                else if (!loading) scheduleSearch();
            }
            if (event.key === 'Tab') closeResults();
        });
        search.addEventListener('blur', () => { cancelSearch(); });
        node('company-clear').addEventListener('click', unlink);
        node('company-unlink').addEventListener('click', unlink);

        function updateVisibility() {
            const codes = selectedServices();
            root.querySelectorAll('[data-service-group]').forEach(group => {
                const active = group.dataset.serviceGroup.split(' ').some(code => codes.includes(code));
                group.hidden = !active;
                group.querySelectorAll('input,select,textarea').forEach(input => { input.disabled = !active; });
            });
            checkboxes.forEach(box => box.closest('label').classList.toggle('is-selected', box.checked));
            node('no-service').hidden = codes.length !== 0;
            // license_status continua sendo enviado porque é obrigatório no controller atual.
            // Mantemos a condição escolhida inclusive durante a edição; sem inferir licenciamento ativo.
            node('license-field').hidden = !codes.some(code => ['RETROATIVAS', 'ACOMPANHAMENTO'].includes(code));
            // EC_SETUP_WAIVER_V3027
            const waiver = field('license_setup_waived');
            const reason = field('license_setup_reason');
            const active = codes.includes('LICENCIAMENTO');
            const waived = active && waiver.value === '1';
            const reasonWrap = root.querySelector('[data-setup-reason-v3027]');
            reasonWrap.hidden = !waived;
            reason.disabled = !waived;
            reason.required = waived;
            root.querySelector('[data-summary-setup-wrapper-v3027]').hidden = !active;
            text(root.querySelector('[data-summary-setup-v3027]'), waived ? 'Isenta · R$ 0,00' : 'Conforme tabela');
            text(node('recurring-title'), ['LICENCIAMENTO','ACOMPANHAMENTO'].filter(code => codes.includes(code)).map(code => code === 'LICENCIAMENTO' ? 'Licenciamento' : 'Acompanhamento').join(' / ') || 'Licenciamento / Acompanhamento');
        }
        field('license_setup_waived').addEventListener('change', updateVisibility);
        function monthlyAverage(value) {
            return value !== '' && Number.isInteger(Number(value)) && Number(value) >= 0 ? Math.floor(Number(value) / 12 + 0.5) : null;
        }
        function periodHint() {
            const date = field('price_date').value;
            const start = field('recurring_from').value, end = field('recurring_to').value;
            if (start || end) return start && end ? 'Período informado manualmente.' : 'Informe as duas datas para definir um período manual.';
            if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return 'O período será calculado após definir a data-base.';
            const [year, month] = date.split('-').map(Number);
            const from = new Date(Date.UTC(year - 1, month - 1, 1));
            const to = new Date(Date.UTC(year, month - 1, 0));
            const fmt = d => d.toLocaleDateString('pt-BR', {timeZone:'UTC'});
            return `Período automático: ${fmt(from)} a ${fmt(to)} (12 meses completos anteriores ao mês da data-base).`;
        }
        function updateSummary() {
            const codes = selectedServices();
            text(node('summary-client'), field('client_name').value.trim() || 'Não informado');
            text(node('summary-cnpj'), field('client_cnpj').value);
            text(node('summary-count'), codes.length);
            const list = node('summary-services');
            list.replaceChildren();
            for (const box of checkboxes.filter(item => item.checked)) {
                const item = document.createElement('li');
                text(item, box.dataset.serviceTitle);
                list.append(item);
            }
            if (!codes.length) { const li = document.createElement('li'); text(li, 'Nenhum serviço selecionado'); list.append(li); }
            const volumes = node('summary-volumes');
            volumes.replaceChildren();
            function pair(label, value) {
                const line = document.createElement('div');
                line.className = 'ec-create26-summary-pair';
                const name = document.createElement('span'), amount = document.createElement('b');
                text(name, label); text(amount, value); line.append(name, amount); volumes.append(line);
            }
            const recurring = monthlyAverage(field('recurring_total').value);
            const nfse = monthlyAverage(field('nfse_total').value);
            text(root.querySelector('[data-average="recurring_total"]'), display(recurring));
            text(root.querySelector('[data-average="nfse_total"]'), display(nfse));
            text(node('reference-period'), periodHint());
            if (codes.some(code => ['LICENCIAMENTO','ACOMPANHAMENTO'].includes(code))) {
                pair('Exportação · 12 meses', display(field('recurring_total').value));
                pair('Média mensal', display(recurring));
            }
            if (codes.includes('RETROATIVAS')) pair('Notas retroativas', display(field('retro_total').value));
            if (codes.includes('DFE')) { pair('DF-e · CNPJs', display(field('dfe_cnpj_count').value)); pair('DF-e · 12 meses', display(field('dfe_total').value)); }
            if (codes.includes('NFSE')) { pair('NFS-e · CNPJs', display(field('nfse_cnpj_count').value)); pair('NFS-e · média mensal', display(nfse)); }
            if (!codes.length) pair('Volumes', '—');
            text(node('summary-validity'), `${display(field('validity_days').value)} dias`);
            text(node('summary-payment'), `${display(field('payment_days').value)} dias`);
            const logo = field('client_logo').files?.[0];
            text(node('logo-name'), logo ? `Arquivo selecionado: ${logo.name}` : '');
        }
        field('client_cnpj').addEventListener('change', () => {
            if (fiscalRoot && field('company_id').value && normalizeCnpj(field('client_cnpj').value).slice(0, 8) !== fiscalRoot) {
                field('company_id').value = '';
                fiscalRoot = null;
                fiscal.hidden = true;
                text(node('company-source'), 'HubSpot vinculado · CNPJ manual');
                text(status, 'CNPJ alterado para outra raiz ou removido. O vínculo fiscal interno foi retirado; confira a empresa do HubSpot.');
            }
        });
        form.addEventListener('input', () => { updateVisibility(); updateSummary(); });
        form.addEventListener('change', () => { updateVisibility(); updateSummary(); });
        form.addEventListener('submit', event => {
            if (loading || submitted) { event.preventDefault(); return; }
            if (!selectedServices().length) {
                event.preventDefault();
                node('no-service').hidden = false;
                checkboxes[0]?.focus();
                return;
            }
            submitted = true;
            updateSave();
        });
        window.addEventListener('pageshow', () => { submitted = false; updateSave(); });
        updateVisibility(); updateSummary(); refreshClear(); restoreExisting();
    }
    function init() { document.querySelectorAll(selector).forEach(boot); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
    document.addEventListener('livewire:navigated', init);
})();
