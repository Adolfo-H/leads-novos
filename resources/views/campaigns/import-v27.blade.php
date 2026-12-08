<x-layouts::app :title="'Importar destinatários'">
    <link rel="stylesheet" href="{{ asset('css/ec-campaign-wizard.css') }}?v=93.2">
    <link rel="stylesheet" href="{{ asset('css/ec-campaign-import-v27.css') }}?v=30.39">
    <main class="v93-page ec-import-v27" data-campaign-import-v27>
        <header class="v93-head">
            <div><small class="v93-kicker">CAMPANHAS DE E-MAIL / CRIAÇÃO</small><h1>Nova campanha</h1><p>Importe os destinatários, confira os impedimentos e continue para a mensagem.</p></div>
            <a class="v93-btn v93-btn-quiet" href="{{ route('campaigns.wizard-v93', ['wizard_id' => $wizardId]) }}">← Voltar à seleção</a>
        </header>
        <nav class="v93-stepper" aria-label="Etapas de criação">
            <span class="active"><b>1</b><span>Selecionar contatos</span></span>
            <span><b>2</b><span>Escrever mensagem</span></span>
            <span><b>3</b><span>Ritmo e revisão</span></span>
        </nav>
        @if ($errors->any())
            <div class="v93-alert v93-alert-error" role="alert"><strong>Confira a importação</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        @if (session('import_notice'))<div class="v93-alert" role="status">{{ session('import_notice') }}</div>@endif
        <div class="ec-import-layout">
            <div class="ec-import-main">
                <section class="v93-card">
                    <div class="v93-card-head"><div><h2>Importar destinatários</h2><p>Adicione contatos externos sem cadastrar no HubSpot.</p></div></div>
                    <nav class="ec-import-tabs" aria-label="Origem dos contatos">
                        @foreach (['all'=>'Todos','hubspot'=>'HubSpot','manual'=>'Cadastro manual','receita'=>'Receita Federal'] as $origin=>$title)
                            <a href="{{ route('campaigns.wizard-v93',['wizard_id'=>$wizardId,'origem'=>$origin]) }}">{{ $title }}</a>
                        @endforeach
                        <span aria-current="page">⇧ Importar lista</span>
                    </nav>
                    <details @if($preview === null) open @endif><summary style="cursor:pointer;color:inherit;font-weight:650;margin:10px 0">{{ $preview === null ? 'Importar arquivo ou colar e-mails' : 'Carregar outra lista' }}</summary>
                    <form method="POST" action="{{ route('campaigns.import-v27.upload') }}" enctype="multipart/form-data" class="v93-editor" data-ec-import-upload>
                        @csrf
                        <input type="hidden" name="wizard_id" value="{{ $wizardId }}">
                        <div><strong class="ec-import-label">Formato da importação</strong>
                            <div class="ec-import-formats" role="group" aria-label="Escolher formato">
                                @foreach ([['sheet','▤','Excel / CSV','.xlsx, .xls, .csv'],['word','W','Word','.docx, .doc'],['pdf','PDF','PDF','PDF com texto'],['paste','≡','Colar e-mails','Ctrl + V / TXT']] as [$key,$symbol,$title,$ext])
                                    <button class="ec-import-format" type="button" data-import-format="{{ $key }}" aria-pressed="{{ $key === 'sheet' ? 'true' : 'false' }}"><span class="ec-import-format-icon">{{ $symbol }}</span><span><strong>{{ $title }}</strong><small>{{ $ext }}</small></span></button>
                                @endforeach
                            </div>
                        </div>
                        <label>Origem da lista <input name="source_label" required maxlength="240" placeholder="Ex.: formulário de inscrição, evento ou lista de clientes autorizados"></label>
                        <div class="ec-import-upload" data-import-file-area>
                            <label><span>Selecionar arquivo (até 8 MB)</span><input name="import_file" type="file" accept=".csv,.xlsx,.xls,.docx,.doc,.pdf,.txt"></label>
                            <small>Arraste para o seletor de arquivos ou clique para escolher. Nenhum arquivo é enviado ao HubSpot.</small>
                        </div>
                        <label data-import-paste-area>Ou cole os endereços<textarea name="paste" rows="5" maxlength="262144" placeholder="Cole a lista aqui, um e-mail por linha ou separados por vírgulas."></textarea></label>
                        <div class="ec-import-actions"><small>Até 5.000 linhas na prévia; o limite da campanha permanece o configurado.</small><button type="submit" class="v93-btn v93-btn-primary">Importar lista →</button></div>
                    </form></details>
                </section>
                @if ($preview !== null && $result !== null)
                    <section class="v93-card ec-import-review">
                        <div class="ec-import-file-info"><span class="ec-import-format-icon">▤</span><div><strong>{{ $preview['file'] }}</strong><small>{{ $preview['source'] }} · Seleção temporária por 30 minutos</small></div><form method="POST" action="{{ route('campaigns.import-v27.discard') }}">@csrf<input type="hidden" name="wizard_id" value="{{ $wizardId }}"><button type="submit" class="v93-btn">Descartar prévia</button></form></div>
                        <details @if(($preview['mapping']['email']??-1)<0) open @endif><summary style="cursor:pointer;font-weight:650;margin:10px 0">Mapeamento de colunas (ajustar se necessário)</summary><p class="ec-import-muted">O sistema detecta automaticamente e-mail, nome, empresa, cargo e tipo quando encontra as colunas. Campos opcionais podem ficar vazios.</p>
                        <form method="POST" action="{{ route('campaigns.import-v27.mapping') }}" class="v93-editor">
                            @csrf<input type="hidden" name="wizard_id" value="{{ $wizardId }}"><input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                            <div class="ec-import-map">
                                @foreach (\App\Services\Campaigns\CampaignImportReview::FIELDS as $key=>$title)
                                    <label>{{ $title }}<select name="mapping[{{ $key }}]" @if($key==='email') required @endif><option value="-1">{{ $key==='email' ? 'Selecione' : 'Não importar' }}</option>@foreach ($preview['table']['columns'] as $i=>$column)<option value="{{ $i }}" @selected(($preview['mapping'][$key]??-1)===$i)>{{ $column }} ({{ $i+1 }})</option>@endforeach</select></label>
                                @endforeach
                            </div>
                            <div class="ec-import-actions"><small>Excel: primeira planilha. Word/PDF: somente e-mails do texto.</small><button class="v93-btn" type="submit">Aplicar mapeamento</button></div>
                        </form></details>
                        {{-- EC_IMPORT_SIMPLIFICADO_V3039 --}}
                        <div class="ec-import-metrics">
                            @foreach ([[count($result['contacts']),'E-mails válidos e distintos'],[$eligibleCount,'Sem impedimento localizado'],[count($blocked),'Impedidos pelo histórico / CRM'],[$result['duplicates'],'Duplicados'],[$result['invalid'],'Inválidos'],[$result['personal'],'E-mails pessoais'],[$result['business'],'Corporativos informados'],[$result['unknown'],'Não classificados']] as [$number,$label])
                                <div><strong>{{ number_format($number,0,',','.') }}</strong><small>{{ $label }}</small></div>
                            @endforeach
                        </div>
                        @if($blockedReasons !== [])
                            <div class="ec-import-notice"><strong>Verificação automática</strong><p>Os contatos impedidos não são adicionados. As correspondências por nome ou domínio de empresa são sinais de exclusão, não vínculos fiscais confirmados.</p>
                                <div style="display:flex;flex-wrap:wrap;gap:6px 16px;margin-top:8px">
                                    @foreach(array_count_values($blockedReasons) as $reason=>$total)
                                        <span>{{ \App\Services\Campaigns\CampaignImportEligibilityService::LABELS[$reason] ?? 'Impedido' }}: <strong>{{ number_format($total,0,',','.') }}</strong></span>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        <div class="ec-import-list-head"><h3>Destinatários encontrados</h3><span>Página {{ $page }} de {{ $pageCount }}</span></div>
                        @if ($contacts === [])
                            <p class="v93-note">Nenhum e-mail válido encontrado. Confira o mapeamento ou carregue outro arquivo.</p>
                        @else
                            <form method="POST" action="{{ route('campaigns.import-v27.add') }}" class="v93-editor" data-ec-import-review>
                                @csrf<input type="hidden" name="wizard_id" value="{{ $wizardId }}"><input type="hidden" name="preview_token" value="{{ $preview['token'] }}"><input type="hidden" name="page" value="{{ $page }}">
                                <input type="hidden" name="selection_capacity" value="{{ max(0,$cap-$selectedCount) }}">
                                <div class="ec-import-global-select" data-import-global-selection>
                                    <div><strong>{{ number_format($markedCount,0,',','.') }} de {{ number_format($eligibleCount,0,',','.') }} marcados no arquivo inteiro</strong><small>Seleção até a capacidade efetiva, na ordem do arquivo. Vagas na campanha: {{ number_format(max(0,$cap-$selectedCount),0,',','.') }}.</small></div>
                                    <div class="ec-import-review-actions">
                                        <button type="submit" name="action" value="mark_all" formnovalidate class="v93-btn" @disabled($eligibleCount===0)>Selecionar até o limite</button>
                                        <button type="submit" name="action" value="clear_marks" formnovalidate class="v93-btn">Limpar</button>
                                    </div>
                                </div>
                                @if ($overflowCount>0)<p class="ec-import-bulk-warning" role="status">{{ number_format($overflowCount,0,',','.') }} elegível(is) excede(m) as vagas disponíveis e ficará(ão) fora da seleção automática. Continuam na prévia; nenhum endereço foi apagado.</p>@endif
                                <div class="ec-import-selection-bar"><label class="ec-import-select-all"><input type="checkbox" data-import-select-all aria-label="Selecionar todos da página"> <strong>Selecionar todos da página</strong></label><span data-import-selected-count aria-live="polite">0 marcados</span><small>As seleções das outras páginas são mantidas.</small></div>
                                <div class="v93-table-scroll"><table class="v93-table ec-import-table"><thead><tr><th>Marcar</th><th>Contato / e-mail</th><th>Empresa / cargo</th><th>Situação</th></tr></thead><tbody>
                                    @foreach ($contacts as $contact)
                                        @php $reason3039 = $blockedReasons[$contact['email']] ?? null; $isBlocked = $reason3039 !== null; $isChosen = isset($chosen[$contact['email']]); $disabled = $isBlocked || $isChosen; @endphp
                                        <tr>
                                            <td><input type="checkbox" name="selected[]" value="{{ $contact['index'] }}" aria-label="Selecionar {{ $contact['email'] }}" @disabled($disabled) @checked(!$disabled && isset($marks[$contact['index']])) data-import-select></td>
                                            <td><strong>{{ $contact['name'] ?: 'Nome não informado' }}</strong><small>{{ $contact['email'] }}</small><small>{{ ['personal'=>'Pessoal','business'=>'Corporativo informado','unknown'=>'Tipo não classificado'][$contact['type']] }}</small></td>
                                            <td>{{ $contact['company'] ?: '—' }}<small>{{ $contact['job'] ?: '—' }}</small></td>
                                            <td><span class="ec-import-state {{ $isBlocked ? 'is-blocked' : ($isChosen ? 'is-added' : '') }}">{{ $isBlocked ? (\App\Services\Campaigns\CampaignImportEligibilityService::LABELS[$reason3039] ?? 'Impedido') : ($isChosen ? 'Já selecionado' : (isset($marks[$contact['index']]) ? 'Sem impedimento localizado' : ($overflowCount>0 ? 'Fora da seleção atual' : 'Sem impedimento localizado'))) }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody></table></div>
                                @if ($pageCount>1)<nav class="ec-import-pager" aria-label="Páginas da prévia"><span>Até 25 contatos por página · seleção preservada</span><div>@if($page>1)<button type="submit" name="action" value="previous_page" formnovalidate class="v93-btn">← Anterior</button>@endif @if($page<$pageCount)<button type="submit" name="action" value="next_page" formnovalidate class="v93-btn">Próxima →</button>@endif</div></nav>@endif
                                <div class="v93-note" style="display:grid;gap:10px">
                                    <strong>Adicionar à campanha</strong>
                                    <p>Uma única referência válida para todos os contatos selecionados. A origem da lista, por si só, não comprova autorização.</p>
                                    <label>Referência da autorização do lote<input name="batch_reference" minlength="8" maxlength="400" required placeholder="Registro verificável da autorização aplicável à lista"></label>
                                    <label class="ec-import-confirm"><input type="checkbox" name="permission_confirmed" value="1" required> Confirmo que a referência é verdadeira, aplica-se aos destinatários selecionados e autoriza a comunicação comercial.</label>
                                    <div class="ec-import-actions"><small>Apenas seleção do rascunho. Nenhum e-mail será enviado aqui.</small><button type="submit" name="action" value="add_batch" class="v93-btn v93-btn-primary" @disabled($eligibleCount===0 || $selectedCount >= $cap)>Adicionar e continuar →</button></div>
                                </div>
                            </form>
                        @endif
                    </section>
                @endif
            </div>
            <aside class="v93-card ec-import-side">
                <h2>Resumo da importação</h2>
                <div class="ec-import-side-stat"><small>Encontrados na prévia</small><strong>{{ number_format(count($result['contacts']??[]),0,',','.') }}</strong></div>
                @if ($preview !== null)
                    <div class="ec-import-side-stat"><small>Marcados · arquivo inteiro</small><strong>{{ number_format($markedCount,0,',','.') }} <span>/ {{ number_format($eligibleCount,0,',','.') }}</span></strong></div>
                    <div class="ec-import-side-stat"><small>Impedidos automaticamente</small><strong>{{ number_format(count($blocked),0,',','.') }}</strong></div>
                    <div class="ec-import-side-stat"><small>Excedentes por capacidade</small><strong>{{ number_format($overflowCount,0,',','.') }}</strong></div>
                @endif
                <div class="ec-import-side-stat"><small>Selecionados na campanha · limite efetivo</small><strong>{{ number_format($selectedCount,0,',','.') }} <span>/ {{ number_format($cap,0,',','.') }}</span></strong></div>
                <div class="v93-note">A seleção do HubSpot, Receita e cadastros manuais permanece intacta. Nenhum envio é iniciado aqui.</div>
                @if($selectedCount>0)<a class="v93-btn v93-btn-primary" href="{{ route('campaigns.wizard-v93',['wizard_id'=>$wizardId,'passo'=>'mensagem']) }}">Continuar para mensagem →</a>@endif
                <a class="v93-btn" href="{{ route('campaigns.wizard-v93',['wizard_id'=>$wizardId]) }}">Ver seleção completa</a>
            </aside>
        </div>
        <footer class="v93-bottom-note">ExportControl Prospector · Importação local · Nenhum envio automático</footer>
    </main>
    <script src="{{ asset('js/ec-campaign-import-v27.js') }}?v=30.39" defer></script>
</x-layouts::app>
