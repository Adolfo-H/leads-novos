{{-- EC_PROPOSALS_V27 | EC_PROPOSAL_CREATE_V3026 --}}
<x-proposals.shell :title="$title" subtitle="Selecione o cliente, escolha os serviços e salve o rascunho para revisar os valores.">
    @php
        $servicesSelected = (array) old('service_codes', $proposal?->service_codes ?? ['LICENCIAMENTO']);
        $fmtDate = static fn($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : ($value ?: '');
        $action = $proposal ? route('proposals.update', $proposal) : route('proposals.store');
        $fill = static fn($name, $default = '') => old($name, $proposal?->{$name} ?? $default);
        $initialHubSpot = $fill('hubspot_company_id');
        $initialDeal = $fill('hubspot_deal_id');
        $serviceDetails = [
            'LICENCIAMENTO' => ['Licenciamento', 'Módulo Exportação', 'Volume anual de NF-e de exportação.'],
            'ACOMPANHAMENTO' => ['Acompanhamento', 'Gestão especializada', 'Mesmo volume de notas de exportação.'],
            'RETROATIVAS' => ['Consultas retroativas', 'Serviço pontual', 'Volume, período e prazo da consulta.'],
            'DFE' => ['DF-e', 'Documentos de terceiros', 'Faixa fixa por CNPJs monitorados.'],
            'NFSE' => ['NFS-e', 'Notas de serviço', 'Volume anual e CNPJs monitorados.'],
        ];
        $icons = [
            'LICENCIAMENTO' => '<rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8m-4-4v4"/>',
            'ACOMPANHAMENTO' => '<path d="M3 14v-3a9 9 0 0 1 18 0v3M3 13h3v6H3zm15 0h3v6h-3zm0 6c0 2-3 2-5 2"/>',
            'RETROATIVAS' => '<path d="M3 12a9 9 0 1 1 2.5 6.5M3 4v8h8m1-5v5l4 2"/>',
            'DFE' => '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7m-7 4h7"/>',
            'NFSE' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6m-6 4h6m-6 4h4"/>',
        ];
    @endphp
    @include('proposals.create-style-v3026')
    <div class="ec-create26 rd04-create" data-ec-proposal-create-v3026 data-company-url="{{ route('proposals.company-picker-v3026') }}">
        <nav class="ec-create26-progress" aria-label="Etapas do rascunho">
            <a href="#ec26-cliente"><span>01</span><div><b>Cliente</b><small>Identificação e contato</small></div></a>
            <i aria-hidden="true"></i>
            <a href="#ec26-servicos"><span>02</span><div><b>Serviços e volumes</b><small>Escopo da proposta</small></div></a>
            <i aria-hidden="true"></i>
            <a href="#ec26-condicoes"><span>03</span><div><b>Condições</b><small>Revisão e rascunho</small></div></a>
        </nav>
        <div class="ec-create26-layout">
            <form action="{{ $action }}" method="post" enctype="multipart/form-data" id="ec26-form" class="ec-create26-form">
                @csrf @if($proposal) @method('PUT') @endif
                <section class="card ec-create26-section" id="ec26-cliente" aria-labelledby="ec26-cliente-title">
                    <header class="ec-create26-heading"><span class="ec-create26-step">01</span><div><h2 id="ec26-cliente-title">Cliente e responsável</h2><p>Vincule uma empresa ou preencha os dados manualmente.</p></div><span class="tag draft">{{ $proposal ? 'Rascunho #'.$proposal->id : 'Novo rascunho' }}</span></header>
                    <div class="ec-create26-picker">
                        <div class="ec-create26-search-box">
                            <label for="ec26-company-search">Empresa no HubSpot <small>Opcional</small></label>
                            <div class="ec-create26-search-input">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg>
                                <input id="ec26-company-search" type="search" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ec26-company-results" autocomplete="off" maxlength="120" placeholder="Digite o nome da empresa para buscar e selecionar" value="{{ $selectedCompany?->name ?? '' }}">
                                <button class="ec-create26-clear" type="button" data-company-clear hidden aria-label="Remover vínculo com a empresa">×</button>
                            </div>
                            <div id="ec26-company-results" class="ec-create26-results" role="listbox" aria-label="Empresas encontradas" hidden></div>
                            <p class="ec-create26-hint" data-company-status role="status" aria-live="polite">{{ $initialHubSpot ? 'Empresa vinculada ao rascunho. Selecione outra apenas se necessário.' : 'Busque no HubSpot já sincronizado com o Prospector. Não é necessário recarregar a página.' }}</p>
                        </div>
                        <input type="hidden" name="hubspot_company_id" value="{{ $initialHubSpot }}">
                        <input type="hidden" name="company_id" value="{{ $fill('company_id') }}">
                        <div class="ec-create26-linked" data-company-card @if(!$initialHubSpot) hidden @endif>
                            <div><span class="ec-create26-dot" aria-hidden="true"></span><strong data-company-label>{{ $selectedCompany?->name ?: ($initialHubSpot ? $fill('client_name') : '') }}</strong><small data-company-source>HubSpot vinculado</small></div>
                            <button type="button" class="btn ec-create26-unlink" data-company-unlink>Remover vínculo</button>
                        </div>
                        <div class="ec-create26-fiscal" data-company-fiscal hidden></div>
                    </div>
                    <div class="formgrid ec-create26-fields">
                        <label>Razão social *<input required name="client_name" maxlength="220" value="{{ $fill('client_name') }}" placeholder="Razão social da empresa"></label>
                        <label>CNPJ <small>Opcional nesta etapa</small><input name="client_cnpj" maxlength="30" value="{{ $fill('client_cnpj') }}" placeholder="00.000.000/0000-00" autocomplete="off"></label>
                        <label>Contato do cliente<input name="client_contact" maxlength="160" value="{{ $fill('client_contact') }}" placeholder="Nome do contato"></label>
                        <label>E-mail do destinatário<input type="email" name="client_email" maxlength="200" value="{{ $fill('client_email') }}" placeholder="contato@empresa.com.br"></label>
                        <label class="full">Logo do cliente — PNG/JPG<span class="ec-create26-upload"><span class="ec-create26-upload-label"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m3 17 6-5 5 4 3-3 4 4"/></svg><span><b>Selecionar imagem</b><small>{{ $proposal?->client_logo_path ? 'Logo já anexado. Selecione outra imagem somente para substituir.' : 'PNG ou JPG, até 4 MB. Obrigatório apenas para emitir o PDF.' }}</small></span></span><input type="file" name="client_logo" accept="image/png,image/jpeg"><span data-logo-name class="ec-create26-file-name"></span></span></label>
                        <label class="full" data-deal-wrapper>Negócio no HubSpot <small>Opcional</small>
                            <select name="hubspot_deal_id" data-deal-select>
                                <option value="">Sem negócio vinculado</option>
                                @if($initialDeal)<option value="{{ $initialDeal }}" selected>Negócio já vinculado ao rascunho</option>@endif
                            </select>
                            <small data-deal-hint>Após escolher a empresa, selecione o negócio pelo nome, se desejar. Sem negócio selecionado, poderá ser criado na emissão, conforme a opção abaixo.</small>
                        </label>
                    </div>
                    <noscript><p class="help">A busca e o resumo dinâmico precisam de JavaScript. Você ainda pode preencher os dados manualmente e salvar o rascunho.</p></noscript>
                </section>
                <section class="card ec-create26-section" id="ec26-servicos" aria-labelledby="ec26-servicos-title">
                    <header class="ec-create26-heading"><span class="ec-create26-step">02</span><div><h2 id="ec26-servicos-title">Serviços e volumes</h2><p>Selecione um ou mais serviços. Ao emitir, cada serviço terá seu próprio número, PDF e negócio (se a publicação estiver habilitada).</p></div></header>
                    <div class="ec-create26-services">
                        @foreach($services as $service)
                            @php $copy = $serviceDetails[$service->service] ?? [$service->name, 'Serviço', 'Consulte o modelo.']; @endphp
                            <label class="ec-create26-choice {{ $service->ready_to_issue ? '' : 'ec-create26-unavailable' }}">
                                <input type="checkbox" name="service_codes[]" value="{{ $service->service }}" data-service-title="{{ $copy[0] }}" @checked(in_array($service->service, $servicesSelected, true))>
                                <span class="ec-create26-service-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{!! $icons[$service->service] ?? $icons['DFE'] !!}</svg></span>
                                <span class="ec-create26-service-text"><strong>{{ $copy[0] }}</strong><small>{{ $copy[1] }}</small><span>{{ $service->ready_to_issue ? $copy[2] : 'Modelo ou tabela indisponível' }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    <div class="ec-create26-no-service" data-no-service hidden>Selecione um serviço para visualizar seus campos.</div>
                    <div class="ec-create26-service-fields" data-service-group="LICENCIAMENTO ACOMPANHAMENTO">
                        <div class="ec-create26-group-title"><h3 data-recurring-title>Licenciamento / Acompanhamento</h3><small>Volume de exportação</small></div>
                        <div class="formgrid ec-create26-fields">
                            <label>Notas fiscais nos últimos 12 meses<input type="number" name="recurring_total" min="1" max="100000000" value="{{ $fill('recurring_total') }}" placeholder="Ex.: 24000"><small>Volume total; média mensal = total ÷ 12, arredondada.</small></label>
                            <div class="ec-create26-metric"><small>Média mensal informada</small><strong data-average="recurring_total">—</strong><span>Notas fiscais / mês</span></div>
                            <label>Período recorrente — início (opcional)<input type="date" name="recurring_from" value="{{ $fmtDate($fill('recurring_from')) }}"></label>
                            <label>Período recorrente — fim (opcional)<input type="date" name="recurring_to" value="{{ $fmtDate($fill('recurring_to')) }}"></label>
                            <p class="ec-create26-period full" data-reference-period>Deixe as duas datas em branco para utilizar os 12 meses completos anteriores à data-base.</p>
                        </div>
                    </div>
                    {{-- EC_SETUP_WAIVER_V3027 --}}
                    <div class="ec-create26-service-fields" data-service-group="LICENCIAMENTO">
                        <div class="ec-create26-group-title"><h3>Implantação do Licenciamento</h3><small>Condição especial por proposta</small></div>
                        <div class="formgrid ec-create26-fields">
                            <label>Cobrança de implantação<select name="license_setup_waived" data-setup-waiver-v3027><option value="0" @selected(!(bool)$fill('license_setup_waived',false))>Cobrar conforme tabela oficial</option><option value="1" @selected((bool)$fill('license_setup_waived',false))>Isentar implantação (R$ 0,00)</option></select><small>Não altera a mensalidade, o reajuste nem os demais serviços.</small></label>
                            <label data-setup-reason-v3027>Motivo da isenção<input name="license_setup_reason" maxlength="240" value="{{ $fill('license_setup_reason') }}" placeholder="Ex.: reativação de cliente já implantado"><small>Registro da condição especial. Revisado pelo gestor na emissão.</small></label>
                        </div>
                    </div>
                    <div class="ec-create26-service-fields" data-service-group="RETROATIVAS">
                        <div class="ec-create26-group-title"><h3>Consultas retroativas</h3><small>Pagamento único</small></div>
                        <div class="formgrid ec-create26-fields">
                            <label class="full">Total de notas retroativas<input type="number" min="1" max="100000000" name="retro_total" value="{{ $fill('retro_total') }}" placeholder="Quantidade total a consultar"></label>
                            <label>Período retroativas — início<input type="date" name="retro_from" value="{{ $fmtDate($fill('retro_from')) }}"></label>
                            <label>Período retroativas — fim<input type="date" name="retro_to" value="{{ $fmtDate($fill('retro_to')) }}"></label>
                            <label class="full">Prazo retroativas (a confirmar)<input name="retro_deadline" maxlength="180" value="{{ $fill('retro_deadline') }}" placeholder="A confirmar após validação da base"></label>
                        </div>
                    </div>
                    <div class="ec-create26-service-fields" data-service-group="DFE">
                        <div class="ec-create26-group-title"><h3>Documentos Fiscais Eletrônicos (DF-e)</h3><small>Preço fixo por faixa de CNPJs</small></div>
                        <div class="formgrid ec-create26-fields">
                            <label>CNPJs monitorados<input type="number" name="dfe_cnpj_count" min="1" max="350" value="{{ $fill('dfe_cnpj_count') }}" placeholder="Ex.: 3"><small>De 1 a 350 CNPJs; não é tarifa por XML.</small></label>
                            <label>Documentos nos últimos 12 meses<input type="number" name="dfe_total" min="0" max="100000000" value="{{ $fill('dfe_total') }}" placeholder="Ex.: 12000"><small>Referência informativa, inclusive zero quando aplicável.</small></label>
                        </div>
                    </div>
                    <div class="ec-create26-service-fields" data-service-group="NFSE">
                        <div class="ec-create26-group-title"><h3>Notas Fiscais de Serviço (NFS-e)</h3><small>Faixas progressivas marginais</small></div>
                        <div class="formgrid ec-create26-fields">
                            <label>CNPJs monitorados<input type="number" name="nfse_cnpj_count" min="1" max="100000" value="{{ $fill('nfse_cnpj_count') }}" placeholder="Ex.: 3"></label>
                            <label>Documentos nos últimos 12 meses<input type="number" name="nfse_total" min="1" max="100000000" value="{{ $fill('nfse_total') }}" placeholder="Ex.: 1200"></label>
                            <div class="ec-create26-metric full"><small>Média mensal de NFS-e</small><strong data-average="nfse_total">—</strong><span>Documentos / mês</span></div>
                        </div>
                    </div>
                    <div class="formgrid ec-create26-fields ec-create26-common">
                        <label>Data-base da precificação<input type="date" required name="price_date" value="{{ $fmtDate($fill('price_date', now('America/Sao_Paulo')->toDateString())) }}"><small>Reajustes aprovados vigentes até essa data.</small></label>
                        <label data-license-field>Situação do Licenciamento<select name="license_status">@foreach(['NAO_ATIVO'=>'Não ativo','ATIVO'=>'Já está ativo','SERA_CONTRATADO_NESTE_PEDIDO'=>'Será contratado neste pedido'] as $code=>$label)<option value="{{ $code }}" @selected($fill('license_status','NAO_ATIVO') === $code)>{{ $label }}</option>@endforeach</select><small>Se também contratar licenciamento neste pedido, indique a opção correspondente.</small></label>
                    </div>
                </section>
                <section class="card ec-create26-section" id="ec26-condicoes" aria-labelledby="ec26-condicoes-title">
                    <header class="ec-create26-heading"><span class="ec-create26-step">03</span><div><h2 id="ec26-condicoes-title">Condições comerciais</h2><p>Revise os dados antes de salvar.</p></div></header>
                    <div class="formgrid ec-create26-fields">
                        <label>Validade (dias)<input type="number" min="1" max="365" required name="validity_days" value="{{ $fill('validity_days',30) }}"></label>
                        <label>Pagamento (dias corridos)<input type="number" min="1" max="365" required name="payment_days" value="{{ $fill('payment_days',10) }}"></label>
                        <label class="full">Responsável pela proposta (ExportControl)<input name="sales_responsible" maxlength="160" value="{{ $fill('sales_responsible') }}" placeholder="Nome cadastrado no gerador oficial"></label>
                        {{-- EC_CRM_PUBLISH_V3027 --}}
                        @if(!$proposal?->parent_id)
                            <label class="full">HubSpot — publicação na emissão<select name="crm_publish"><option value="1" @selected((bool)$fill('crm_publish',!$proposal))>Criar negócio se necessário e publicar itens de linha</option><option value="0" @selected(!(bool)$fill('crm_publish',!$proposal))>Emitir somente no Prospector (sem publicação automática)</option></select><small>Cada serviço será uma proposta e um negócio independente na emissão. Para múltiplos serviços, deixe o negócio em branco. Para serviço único, o negócio escolhido precisa ter associação principal/única, moeda BRL e nenhum item de outra origem. Sem empresa vinculada, a emissão fica salva e o CRM fica pendente. Salvar rascunho não envia nada.</small></label>
                        @else
                            <input type="hidden" name="crm_publish" value="0"><p class="sub full">Revisões preservam o negócio anterior e não publicam novos itens automaticamente.</p>
                        @endif
                        <label class="full">Observações da proposta<textarea name="notes" maxlength="4000" rows="3" placeholder="Esclarecimentos de escopo, prazos e negociação">{{ $fill('notes') }}</textarea></label>
                    </div>
                    <div class="ec-create26-footer"><div><strong>Próximo passo: revisão do rascunho</strong><p>Salvar não gera PDF, não consome número e não envia e-mail.</p></div><button class="btn primary" type="submit" data-save-draft>Salvar rascunho</button></div>
                </section>
            </form>
            <aside class="ec-create26-aside" aria-label="Resumo da proposta">
                <section class="card ec-create26-summary">
                    <div class="rd04-summary-caption">RESUMO DO RASCUNHO</div><div class="ec-create26-summary-head"><span class="ec-create26-summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7m-7 4h7"/></svg></span><div><h2>Resumo da proposta</h2><p>Atualizado durante o preenchimento</p></div></div>
                    <div class="ec-create26-summary-item"><small>Cliente</small><strong data-summary-client>{{ $fill('client_name') ?: 'Não informado' }}</strong><span data-summary-cnpj>{{ $fill('client_cnpj') }}</span></div>
                    <div class="ec-create26-summary-item"><small>Serviços selecionados <b data-summary-count>{{ count($servicesSelected) }}</b></small><ul data-summary-services>@foreach($servicesSelected as $code)<li>{{ $serviceDetails[$code][0] ?? $code }}</li>@endforeach</ul></div>
                    <div class="ec-create26-summary-item"><small>Volumes de referência</small><div data-summary-volumes><span>Informe os volumes dos serviços.</span></div></div>
                    <div class="ec-create26-summary-item"><small>Condições comerciais</small><div class="ec-create26-summary-pair"><span>Validade</span><b data-summary-validity>{{ $fill('validity_days',30) }} dias</b></div><div class="ec-create26-summary-pair"><span>Pagamento</span><b data-summary-payment>{{ $fill('payment_days',10) }} dias</b></div></div>
                    <div class="ec-create26-summary-item" data-summary-setup-wrapper-v3027><small>Implantação do Licenciamento</small><strong data-summary-setup-v3027>{{ $fill('license_setup_waived',false) ? 'Isenta · R$ 0,00' : 'Conforme tabela' }}</strong></div>
                    @if($proposal?->price_snapshot)
                        @php $quote = $proposal->price_snapshot; @endphp
                        <div class="ec-create26-quote"><small>Último cálculo salvo (com tributos)</small><strong>R$ {{ number_format((float)($quote['monthly_final'] ?? 0),2,',','.') }}<span>/mês</span></strong><div class="ec-create26-summary-pair"><span>Implantação + avulsos</span><b>R$ {{ number_format((float)($quote['one_time_final'] ?? 0),2,',','.') }}</b></div><p>Salve para recalcular conforme os dados atuais.</p></div>
                    @else
                        <div class="ec-create26-quote"><small>Valores da proposta</small><strong class="ec-create26-await">A calcular</strong><p>O sistema utiliza a tabela oficial e os tributos ao salvar o rascunho.</p></div>
                    @endif
                    <button class="btn primary ec-create26-save" type="submit" form="ec26-form" data-save-draft>Salvar rascunho <span aria-hidden="true">→</span></button>
                    <a class="btn ec-create26-back" href="{{ route('proposals.index') }}">Voltar à lista</a>
                </section>
                <div class="ec-create26-safe"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m12 3 8 3v6c0 5-4 8-8 10-4-2-8-5-8-10V6zM8 12l3 3 5-6"/></svg><div><strong>Rascunho sem numeração</strong><p>Emissão e PDF permanecem sob controle do gestor.</p><small>@if($numbering?->reconciled_at) Próximo número disponível: {{ $numbering->next_number }}. @else Numeração bloqueada até conciliação do histórico. @endif</small></div></div>
            </aside>
        </div>
    </div>
    <script src="{{ asset('js/ec-proposal-create-v3026.js') }}" defer></script>
</x-proposals.shell>
