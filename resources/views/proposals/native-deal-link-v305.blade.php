{{-- EC_PROPOSAL_ACTIVITY_V305 --}}
@if($canManage && $proposal->origin !== 'imported' && $proposal->status !== 'generating')
    @php
        $dealOptionsV305 = $company ? \App\Services\Proposals\ProposalActivityV305::deals((int)$company->id) : collect();
    @endphp
    <div class="ecp-block ecp-spaced" id="ec-deal-link-v305">
        <h3>{{ $deal ? 'Alterar vínculo do negócio' : 'Vincular negócio existente' }}</h3>
        <p class="ecp-sub">Selecione o negócio já criado no HubSpot ou informe o ID/link dele. O vínculo será registrado nesta versão, sem enviar documentos, alterar a etapa do negócio ou presumir aceite.</p>
        <form action="{{ route('proposals.deal-link-v305',$proposal) }}" method="POST" class="formgrid" style="align-items:start">
            @csrf
            @if(!$company)
                <label class="full">ID externo da empresa no HubSpot<input name="company_external_id" value="{{ old('company_external_id') }}" inputmode="numeric" pattern="[1-9][0-9]{0,19}" required placeholder="ID da empresa já cadastrada no espelho"><small>Confira o ID da empresa no endereço do registro HubSpot.</small></label>
            @endif
            @if($company)
                <label class="full">Negócios da empresa<select name="deal_external_id"><option value="">Selecione um negócio…</option>@foreach($dealOptionsV305 as $optionV305)<option value="{{ $optionV305->hubspot_id }}" @selected((string)old('deal_external_id')===(string)$optionV305->hubspot_id)>{{ $optionV305->name ?: 'Negócio sem nome' }} · {{ $optionV305->stage_label ?: 'Etapa não informada' }} · #{{ $optionV305->hubspot_id }}</option>@endforeach</select><small>{{ $dealOptionsV305->isEmpty() ? 'Nenhum negócio elegível no espelho local. Use o ID ou link abaixo.' : 'Negócios já sincronizados desta empresa (até 200). A lista não altera o CRM.' }}</small></label>
            @endif
            <label class="full">Ou ID externo / link do negócio<input name="deal_lookup" value="{{ old('deal_lookup') }}" maxlength="500" placeholder="ID numérico ou link do negócio no HubSpot"><small>Para um negócio recém-criado que ainda não está na lista, a busca por ID sincroniza apenas esse registro no espelho local.</small></label>
            <label class="choice full"><input name="confirm_link" type="checkbox" value="1" required>Confirmo que o negócio selecionado corresponde a esta proposta e empresa.</label>
            <div class="full"><button class="ecp-btn ecp-btn-primary" type="submit">{{ $deal ? 'Salvar vínculo' : 'Vincular negócio' }}</button></div>
        </form>
    </div>
@endif
