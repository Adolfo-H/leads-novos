{{-- EC_PUBLISHED_CALENDAR_V3037 — the private ICS URL is never rendered back. --}}
<details class="ag-add" @if($accounts->where('provider','ics')->isEmpty()) open @endif>
    <summary>+ Adicionar agenda do Outlook / Teams ou Google</summary>
    <form action="{{ route('agenda.connect-ics-v3036') }}" method="POST" autocomplete="off" style="display:grid;gap:9px;margin-top:12px">
        @csrf
        <label for="agenda36-name" class="ag-sub">Nome da agenda</label>
        <input id="agenda36-name" name="ics_name" type="text" maxlength="100" required placeholder="Ex.: Google — Comercial">
        <label for="agenda36-url" class="ag-sub">Link privado ICS / iCal</label>
        <input id="agenda36-url" name="ics_url" type="password" maxlength="4096" required autocomplete="new-password" spellcheck="false" placeholder="Cole o endereço secreto do calendário">
        <label class="ag-check" style="align-items:flex-start"><input type="checkbox" name="ics_confirm" value="1" required>Tenho autorização para conectar este calendário e entendo que seu link dá acesso aos dados publicados.</label>
        <div class="ag-actions"><button type="submit" class="ag-btn ag-primary">Conectar agenda</button></div>
    </form>
    <details class="ag-guide"><summary>Onde encontro o link?</summary>
        <p class="ag-sub"><a href="https://outlook.live.com/calendar/0/view/week" target="_blank" rel="noopener noreferrer">Outlook / Teams:</a> Configurações → Calendário → Calendários compartilhados → Publicar um calendário → ICS. Use uma agenda comercial e publique detalhes se quiser os links de reunião.</p>
        <p class="ag-sub" style="margin-top:8px"><a href="https://calendar.google.com/" target="_blank" rel="noopener noreferrer">Google Agenda:</a> Configurações → sua agenda → Integrar agenda → Endereço secreto no formato iCal. Não torne o calendário público.</p>
    </details>
    <p class="ag-note">Após conectar, escolha a visibilidade, salve e sincronize. Não envie o link ICS por mensagem. Se o provedor não publicar o link de uma reunião, o botão não aparecerá.</p>
</details>
