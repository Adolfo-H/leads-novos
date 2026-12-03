{{-- EC_DETAIL_LAYOUT_V3022 --}}
{{-- EC_CRM_CONFIRMATION_V3012 --}}
{{-- EC_PROPOSAL_ACTIVITY_V305 --}}
@if($canManage && $proposal->origin !== 'imported' && $proposal->status !== 'generating')
    {{-- EC_CRM_DECISION_V309 --}}
    @php
        $dealOptionsV305 = $company ? \App\Services\Proposals\ProposalActivityV305::deals((int)$company->id) : collect();
    @endphp
    <details class="ecp-disclosure ecp-spaced" id="ec-deal-link-v305" @if(($crmNative3012['state'] ?? '') !== 'linked' || $errors->has('deal_external_id') || $errors->has('deal_lookup') || $errors->has('company_external_id') || $errors->has('confirm_link') || $errors->has('confirm_secondary')) open @endif>
        <summary>{{ ($crmNative3012['state'] ?? '') === 'linked' ? 'Alterar vínculo do negócio' : 'Vincular negócio existente' }}</summary>
        <div class="ecpd-disclosure-body">
        <p class="ecp-sub">Selecione o negócio já criado no HubSpot ou informe o ID/link dele. A situação comercial pode acompanhar o negócio confirmado nesta versão, salvo decisão individual, sem enviar documentos, alterar o negócio remoto ou registrar aceite formal.</p>
        <form action="{{ route('proposals.deal-link-v305',$proposal) }}" method="POST" class="formgrid" style="align-items:start">
            @csrf
            @if(!$company)
                <label class="full">ID externo da empresa no HubSpot<input name="company_external_id" value="{{ old('company_external_id') }}" inputmode="numeric" pattern="[1-9][0-9]{0,19}" required placeholder="ID da empresa já cadastrada no espelho"><small>Confira o ID da empresa no endereço do registro HubSpot.</small></label>
            @endif
            @if($company)
                <label class="full">Negócios da empresa<select name="deal_external_id"><option value="">Selecione um negócio…</option>@foreach($dealOptionsV305 as $optionV305)<option value="{{ $optionV305->hubspot_id }}" @selected((string)old('deal_external_id')===(string)$optionV305->hubspot_id)>{{ $optionV305->name ?: 'Negócio sem nome' }} · {{ $optionV305->stage_label ?: 'Etapa não informada' }} · #{{ $optionV305->hubspot_id }}</option>@endforeach</select><small>{{ $dealOptionsV305->isEmpty() ? 'Nenhum negócio elegível no espelho local. Use o ID ou link abaixo.' : 'Negócios já sincronizados desta empresa (até 200). A lista não altera o CRM.' }}</small></label>
            @endif
            <label class="full">Ou ID externo / link do negócio<input name="deal_lookup" value="{{ old('deal_lookup') }}" maxlength="500" placeholder="ID numérico ou link do negócio no HubSpot"><small>Para um negócio recém-criado que ainda não está na lista, a busca por ID sincroniza apenas esse registro no espelho local.</small></label>
            <label class="choice full"><input name="confirm_secondary" type="checkbox" value="1">Confirmo vínculo com empresa secundária realmente associada ao negócio (se aplicável).</label>
            <label class="choice full"><input name="confirm_link" type="checkbox" value="1" required>Confirmo que o negócio selecionado corresponde a esta proposta e empresa.</label>
            <div class="full"><button class="ecp-btn ecp-btn-primary" type="submit">{{ ($crmNative3012['state'] ?? '') === 'linked' ? 'Salvar vínculo' : 'Vincular negócio' }}</button></div>
        </form>
        </div>
    </details>
    @include('proposals.crm-none-v309',['noneProposal309'=>$proposal])
@endif
