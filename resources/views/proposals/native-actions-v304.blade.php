{{-- EC_DETAIL_V3033 --}}
@if($canManage && in_array($proposal->status,['draft','generation_failed'],true))
    <section class="ecp-panel" id="ecpd-issue-v3033"><div class="ecp-head"><h2>{{ $proposal->status === 'generation_failed' ? 'Reprocessar PDF (mesmos números)' : 'Emitir proposta oficial' }}</h2></div><p class="ecp-sub">Exige dados e logo completos, precificação aprovada e numeração conciliada. Nenhum e-mail será enviado.</p>
        <form method="POST" action="{{ route('proposals.issue',$proposal) }}" style="margin-top:13px">@csrf<label class="choice"><input type="checkbox" name="confirm_issue" value="1" required>Confirmo revisão comercial, dados e documento.@if($proposal->getAttribute('crm_publish') && !$proposal->parent_id) Autorizo também a publicação dos itens no HubSpot após gerar os PDFs.@endif</label><button class="ecp-btn ecp-btn-primary" type="submit" style="margin-top:10px">{{ $proposal->status==='generation_failed'?'Reprocessar documentos':($proposal->parent_id?'Emitir PDF da revisão (mesmo número)':(\App\Services\Proposals\ProposalSplitV3028::needsSplit($proposal)?'Emitir propostas separadas por serviço':'Emitir PDF e reservar números')) }}</button></form>
    </section>
@endif
@if($canManage && in_array($proposal->status,['issued','sent','accepted','partially_accepted'],true))
    <section class="ecp-panel" id="ecpd-register-v3033"><div class="ecp-head"><h2>Registrar andamento</h2></div><p class="ecp-sub">Registro manual da situação desta versão, com evidência. Não envia e-mail e não presume aceite. Para propostas com publicação HubSpot habilitada, registrar Enviada ao cliente também tenta atualizar a etapa do negócio correspondente.</p>
        <form method="POST" action="{{ route('proposals.status',$proposal) }}" class="formgrid" style="margin-top:12px">@csrf
            <label class="full">Nova situação<select name="status"><option value="sent">Enviada ao cliente</option><option value="accepted">Aceita (com confirmação inequívoca)</option><option value="declined">Recusada</option></select></label>
            <fieldset class="full"><legend>Serviços efetivamente aceitos (obrigatório para aceite)</legend>@foreach((array)$proposal->service_codes as $service)<label class="choice" style="margin-top:5px"><input type="checkbox" name="accepted_services[]" value="{{ $service }}" @checked(in_array($service,(array)($proposal->accepted_services??[]),true))>{{ $service }}</label>@endforeach<small>Aceite parcial é registrado separadamente.</small></fieldset>
            <label class="full">Evidência / referência do aceite ou envio<textarea required name="evidence" minlength="8" maxlength="1500" placeholder="Ex.: e-mail enviado em... / cliente aprovou serviços e números..."></textarea></label><button class="ecp-btn ecp-btn-primary" type="submit">Registrar situação</button>
        </form>
    </section>
@endif
