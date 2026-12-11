<x-layouts::app title="Agenda">
    <link rel="stylesheet" href="{{ asset('css/ec-agenda-microsoft.css') }}?v=3">
    <div class="ec-ms-agenda" data-ec-redesign="agenda-microsoft">
        <header class="ms-head">
            <div><a class="ms-back" href="{{ route('agenda.index') }}">← Agenda da equipe</a><h1>Minhas reuniões</h1><p>Crie, organize e acompanhe suas reuniões do Teams e do Outlook sem sair do Prospector.</p></div>
            @if($canWrite)<a class="ms-btn ms-primary" href="#ms-new">+ Nova reunião</a>@endif
        </header>
        @if(session('ms_ok'))<div class="ms-notice" role="status">{{ session('ms_ok') }}</div>@endif
        @if(session('ms_error'))<div class="ms-notice ms-error" role="alert">{{ session('ms_error') }}</div>@endif
        @if($errors->any())<div class="ms-notice ms-error" role="alert">Confira os dados e a confirmação da operação.</div>@endif
        <section class="ms-card" aria-label="Conexão Microsoft">
            <div class="ms-row"><div><h2>Conta Microsoft 365</h2><p>{{ $connected ? 'Conectada · '.$linkedEmail : 'Conecte a conta Microsoft autorizada para o seu usuário.' }}</p></div><span class="ms-pill {{ $connected ? 'ms-positive' : '' }}">{{ $connected ? 'Conectada' : 'Não conectada' }}</span></div>
            @unless($ready)<p class="ms-notice ms-error">A migration da agenda Microsoft precisa ser executada pelo administrador.</p>@endunless
            @unless($configured)
                <div class="ms-notice ms-setup" role="status">
                    <strong>Integração ainda não habilitada</strong>
                    <p>Para liberar a conexão, o administrador precisa configurar o aplicativo Microsoft 365 uma única vez.</p>
                    <ol class="ms-setup-steps">
                        <li>Registrar o Prospector no Microsoft Entra e autorizar o acesso delegado ao calendário.</li>
                        <li>Executar o assistente <code>configurar.sh</code> no servidor, com as credenciais do aplicativo.</li>
                        <li>Voltar a esta tela e conectar sua conta Microsoft autorizada.</li>
                    </ol>
                    <div class="ms-actions">
                        <a class="ms-btn" href="https://entra.microsoft.com/" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Abrir Microsoft Entra</a>
                        <a class="ms-btn" href="{{ route('agenda.microsoft.index') }}">Verificar configuração</a>
                    </div>
                    <p class="ms-small">A agenda ICS continua disponível. Não informe senhas ou segredos nesta tela.</p>
                </div>
            @endunless
            @if($ready && $configured && $authorizedEmail === null)
                <p class="ms-notice">Seu usuário não está autorizado a conectar a conta Microsoft configurada. A agenda ICS permanece disponível.</p>
            @endif
            @if($ready && $configured && $authorizedEmail !== null)
                <p class="ms-small">Conta autorizada: <strong>{{ $authorizedEmail }}</strong>. Seu login no Prospector não será alterado.</p>
                <form method="POST" action="{{ route('agenda.microsoft.connect') }}" class="ms-actions">@csrf
                    <label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Autorizo o Prospector a consultar e gerenciar meu calendário Microsoft.</label>
                    <button type="submit" class="ms-btn {{ $connected ? '' : 'ms-primary' }}">{{ $connected ? 'Reconectar Microsoft' : 'Conectar Microsoft 365' }}</button>
                </form>
            @endif
            @if($hasConnection)
                <details class="ms-disconnect"><summary>Desconectar conta</summary><form method="POST" action="{{ route('agenda.microsoft.disconnect') }}" class="ms-actions">@csrf<label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Remover as credenciais locais sem apagar reuniões.</label><button class="ms-btn" type="submit">Desconectar</button></form></details>
            @endif
            <p class="ms-small">Somente sua agenda padrão; nenhum acesso de escrita a calendários de outros usuários. A agenda ICS da equipe permanece separada.</p>
        </section>
        @if($error !== null)<div class="ms-notice ms-error" role="alert">{{ $error }} Não interprete esta falha como ausência de reuniões.</div>@endif
        @if($unresolved !== [])
            <section class="ms-card ms-warning" aria-label="Operações sem confirmação"><h2>Conferência necessária</h2><p>Há uma alteração sem resultado confirmado. Novas gravações estão bloqueadas para evitar convites repetidos. Confira o calendário, os participantes e os avisos de envio antes de liberar.</p>
                @foreach($unresolved as $operation)
                    <div class="ms-pending"><strong>{{ ['create'=>'Criação','update'=>'Alteração','cancel'=>'Cancelamento'][$operation['kind']] ?? 'Operação' }}</strong><p>{{ $operation['created'] }} (UTC) · {{ $operation['state'] === 'uncertain' ? 'Sem confirmação' : 'Em processamento ou interrompida' }}</p>
                        @if($connected && $error === null && $operation['reconcilable'])<form method="POST" action="{{ route('agenda.microsoft.reconcile') }}" class="ms-actions">@csrf<input type="hidden" name="operation" value="{{ $operation['id'] }}"><label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Conferi o resultado remoto e não quero reenviar automaticamente.</label><button class="ms-btn" type="submit">Registrar conferência</button></form>@endif
                    </div>
                @endforeach
            </section>
        @endif
        @if($connected)
            <div class="ms-grid">
                <section class="ms-card" aria-label="Calendário Microsoft">
                    <div class="ms-row"><div><h2>Meu calendário</h2><p>Horário de Brasília · leitura direta do Microsoft 365</p></div><a class="ms-btn" href="{{ route('agenda.microsoft.index',['from'=>$from,'until'=>$until]) }}">Atualizar</a></div>
                    <form method="GET" action="{{ route('agenda.microsoft.index') }}" class="ms-filter"><label>De<input name="from" type="date" value="{{ $from }}" required></label><label>Até<input name="until" type="date" value="{{ $until }}" required></label><button class="ms-btn" type="submit">Consultar</button></form>
                    @if($error === null)
                        <div class="ms-row ms-list-count"><span>{{ count($events) }} compromisso(s)</span><span>Intervalo máximo: 31 dias</span></div>
                        @forelse($events as $event)
                            <article class="ms-event {{ $selected && $selected['id'] === $event['id'] ? 'ms-selected' : '' }}">
                                <div class="ms-event-time"><strong>{{ \Carbon\CarbonImmutable::parse($event['start'], 'America/Sao_Paulo')->format('d/m') }}</strong><span>{{ $event['all_day'] ? 'Dia inteiro' : substr($event['start'],11,5) }}</span></div>
                                <div class="ms-event-info"><a href="{{ route('agenda.microsoft.index',['from'=>$from,'until'=>$until,'event'=>$event['id']]) }}"><strong>{{ $event['subject'] !== '' ? $event['subject'] : 'Sem título' }}</strong></a><p>{{ substr($event['start'],11,5) }} – {{ substr($event['end'],11,5) }} · {{ count($event['attendees']) }} convidado(s)</p><p>{{ $event['cancelled'] ? 'Cancelada' : ($event['editable'] ? 'Organizada por você' : 'Somente consulta') }}@if($event['online']) · Online @endif</p></div>
                                <a class="ms-btn" href="{{ route('agenda.microsoft.index',['from'=>$from,'until'=>$until,'event'=>$event['id']]) }}">Detalhes</a>
                            </article>
                        @empty<p class="ms-empty">Nenhum compromisso retornado neste período.</p>@endforelse
                    @endif
                </section>
                <aside class="ms-side">
                    @if($selected !== null)
                        <section class="ms-card" aria-label="Detalhes da reunião">
                            <div class="ms-row"><h2>{{ $selected['subject'] !== '' ? $selected['subject'] : 'Sem título' }}</h2><a class="ms-back" href="{{ route('agenda.microsoft.index',['from'=>$from,'until'=>$until]) }}">Fechar</a></div>
                            <p>{{ str_replace('T',' ',$selected['start']) }} até {{ str_replace('T',' ',$selected['end']) }} · Brasília</p><p>Organizador: {{ $selected['organizer'] ?: 'Não informado' }}</p>
                            @if($selected['location'] !== '')<p>Local: {{ $selected['location'] }}</p>@endif
                            @if($selected['body_preview'] !== '')<p class="ms-preview">{{ $selected['body_preview'] }}</p>@endif
                            @if($selected['join_url'] !== null && !$selected['cancelled'])<a class="ms-btn ms-primary" href="{{ $selected['join_url'] }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Entrar no Teams ↗</a><p class="ms-small">O link também pode ser copiado pelo menu do navegador.</p>@elseif($selected['online'])<p class="ms-notice">Link Teams ainda não retornado ou não reconhecido. Atualize a agenda; não crie outra reunião.</p>@endif
                            <h3>Participantes</h3>
                            @forelse($selected['attendees'] as $person)
                                <div class="ms-person"><div><strong>{{ $person['name'] ?: $person['address'] }}</strong><small>{{ $person['address'] }} · {{ $person['type'] === 'required' ? 'Obrigatório' : ($person['type'] === 'optional' ? 'Opcional' : 'Recurso/outro') }}</small></div><span class="ms-pill">{{ \App\Services\Agenda\MicrosoftMeetingData::responseLabel($person['response']) }}</span></div>
                            @empty<p>Sem convidados.</p>@endforelse
                            @if($canWrite && $selected['editable'])
                                <details class="ms-detail"><summary>Editar / remarcar / convidados</summary>
                                    <form method="POST" action="{{ route('agenda.microsoft.update') }}" class="ms-form">@csrf
                                        <input type="hidden" name="operation" value="{{ $updateOperation }}"><input type="hidden" name="event_id" value="{{ $selected['id'] }}"><input type="hidden" name="change_key" value="{{ $selected['change_key'] }}">
                                        <label>Título<input name="subject" maxlength="250" value="{{ $selected['subject'] }}" required></label>
                                        <div class="ms-dates"><label>Início<input name="start" type="datetime-local" value="{{ $selected['start'] }}" required></label><label>Fim<input name="end" type="datetime-local" value="{{ $selected['end'] }}" required></label></div>
                                        <label>Local<input name="location" maxlength="200" value="{{ $selected['location'] }}"></label>
                                        <label>Obrigatórios (e-mails)<textarea name="required_attendees" maxlength="13000" rows="3">{{ implode("\n",array_column(array_filter($selected['attendees'],fn($p)=>$p['type']==='required'),'address')) }}</textarea></label>
                                        <label>Opcionais (e-mails)<textarea name="optional_attendees" maxlength="13000" rows="2">{{ implode("\n",array_column(array_filter($selected['attendees'],fn($p)=>$p['type']==='optional'),'address')) }}</textarea></label>
                                        @if(!$selected['online'] && $teams)<label class="ms-check"><input type="checkbox" name="teams" value="1"> Adicionar reunião do Teams</label>@endif
                                        <p class="ms-small">A descrição original e o link de uma reunião online existente não serão substituídos. Alterar ou remover convidados gera avisos conforme as regras do Outlook.</p>
                                        <label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Confirmo a atualização e os possíveis avisos aos participantes.</label><button class="ms-btn ms-primary" type="submit">Salvar alterações</button>
                                    </form>
                                </details>
                                <details class="ms-detail ms-danger"><summary>Cancelar reunião</summary><form method="POST" action="{{ route('agenda.microsoft.cancel') }}" class="ms-form">@csrf<input type="hidden" name="operation" value="{{ $cancelOperation }}"><input type="hidden" name="event_id" value="{{ $selected['id'] }}"><input type="hidden" name="change_key" value="{{ $selected['change_key'] }}"><label>Motivo para os convidados (opcional)<textarea name="comment" maxlength="1000" rows="2"></textarea></label><label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Confirmo o cancelamento desta reunião e o aviso aos convidados.</label><button class="ms-btn ms-danger-btn" type="submit">Confirmar cancelamento</button></form></details>
                            @else<p class="ms-notice">Somente consulta. Alterações exigem que você seja o organizador de um evento individual, sem recursos ou condições especiais, e que não haja operação pendente.</p>@endif
                        </section>
                    @endif
                    @if($canWrite)
                        <section class="ms-card" id="ms-new" aria-label="Nova reunião"><h2>Nova reunião</h2><p>Os convites serão enviados pelo Microsoft 365 da sua conta.</p>
                            <form method="POST" action="{{ route('agenda.microsoft.store') }}" class="ms-form">@csrf<input type="hidden" name="operation" value="{{ $createOperation }}">
                                <label>Assunto<input name="subject" maxlength="250" placeholder="Demonstração comercial" required></label>
                                <div class="ms-dates"><label>Início<input name="start" type="datetime-local" value="{{ $defaultStart }}" required></label><label>Fim<input name="end" type="datetime-local" value="{{ $defaultEnd }}" required></label></div>
                                <label class="ms-check"><input type="checkbox" name="teams" value="1" @checked($teams) @disabled(!$teams)> Criar link do Microsoft Teams</label>
                                @unless($teams)<p class="ms-small">A Microsoft não confirmou a geração automática de links Teams neste calendário. É possível criar compromissos sem link ou incluir um link existente na pauta; uma assinatura pessoal paga não garante esse recurso.</p>@endunless
                                <label>Local (opcional)<input name="location" maxlength="200" placeholder="Online ou endereço"></label>
                                <label>Convidados obrigatórios<textarea name="required_attendees" maxlength="13000" rows="3" placeholder="pessoa@empresa.com"></textarea></label>
                                <label>Convidados opcionais<textarea name="optional_attendees" maxlength="13000" rows="2" placeholder="pessoa@empresa.com"></textarea></label><p class="ms-small">Um e-mail por linha ou separado por vírgula. Até 50 convidados no total.</p>
                                <label>Pauta / descrição<textarea name="notes" maxlength="4000" rows="4" placeholder="Objetivo e assuntos da reunião"></textarea></label>
                                <label class="ms-check"><input type="checkbox" name="confirm" value="1" required> Conferi os horários e convidados. Autorizo a criação e o envio dos convites.</label>
                                <button class="ms-btn ms-primary" type="submit">Criar reunião e convidar</button>
                            </form>
                        </section>
                    @endif
                </aside>
            </div>
        @endif
    </div>
</x-layouts::app>
