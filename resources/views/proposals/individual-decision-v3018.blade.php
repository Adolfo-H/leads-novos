{{-- EC_DETAIL_LAYOUT_V3022 --}}
{{-- EC_INDIVIDUAL_DECISION_V3018 --}}
@php
    $individualId3018 = (int) $individualProposal3018->id;
    $individualActive3018 = \App\Services\Proposals\ProposalIndividualDecisionV3018::active($individualId3018);
    $individualHistory3018 = \App\Services\Proposals\ProposalIndividualDecisionV3018::history($individualId3018);
    $individualStatus3018 = \App\Services\Proposals\ProposalCommercialStatusV30::displayEffective($individualId3018, (string) $individualProposal3018->status);
    $individualEditable3018 = auth()->user()?->isCommercialManager() && \App\Services\Proposals\ProposalIndividualDecisionV3018::editable($individualProposal3018);
    $individualOptions3018 = \App\Services\Proposals\ProposalIndividualDecisionV3018::OPTIONS;
@endphp
@if($individualEditable3018 || $individualHistory3018 !== [])
<section class="ecp-panel ecpd-decision" data-individual-decision-v3018="{{ $individualActive3018 ?? 'automatic' }}">
    <div class="ecp-head">
        <h2>Situação individual da proposta</h2>
        @include('proposals.detail-status-v3022',['detailState3022'=>$individualStatus3018,'detailLabel3022'=>\App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$individualStatus3018] ?? $individualStatus3018])
    </div>
    @if($individualActive3018 !== null)
        <p style="margin:8px 0"><strong>Decisão individual registrada.</strong> Prevalece sobre a etapa do negócio e sobre novas conferências de anexos.</p>
    @elseif($individualStatus3018 === 'accepted' && $individualEditable3018)
        <p style="margin:8px 0">Aceite indicado pela etapa do negócio. Confira se esta proposta específica foi aceita; um negócio pode conter várias propostas e serviços diferentes.</p>
    @else
        <p style="margin:8px 0">O vínculo ao HubSpot e a situação desta proposta são independentes.</p>
    @endif
    @if($individualEditable3018)
        <details class="ecp-disclosure ecp-spaced" @if($errors->has('individual_state') || $errors->has('individual_reason')) open @endif>
            <summary>Alterar situação individual</summary>
            <div class="ecpd-disclosure-body">
        <form method="POST" action="{{ route('proposals.individual-status-v3018', $individualProposal3018) }}" style="display:grid;gap:10px;margin-top:12px">
            @csrf
            <label style="display:grid;gap:5px">Situação desta proposta (somente esta versão)
                <select name="individual_state" required style="width:100%;padding:9px;border:1px solid #cbdde1;border-radius:7px">
                    @foreach($individualOptions3018 as $individualKey3018 => $individualLabel3018)
                        <option value="{{ $individualKey3018 }}" @selected(old('individual_state', $individualActive3018 ?? 'automatic') === $individualKey3018)>{{ $individualLabel3018 }}</option>
                    @endforeach
                </select>
            </label>
            <label style="display:grid;gap:5px">Justificativa / evidência
                <textarea name="individual_reason" rows="2" required minlength="8" maxlength="1500" style="width:100%;padding:9px;border:1px solid #cbdde1;border-radius:7px" placeholder="Ex.: cliente aceitou apenas o licenciamento; recusou as retroativas.">{{ old('individual_reason') }}</textarea>
            </label>
            @error('individual_state')<small role="alert" style="color:#a23b43">{{ $message }}</small>@enderror
            @error('individual_reason')<small role="alert" style="color:#a23b43">{{ $message }}</small>@enderror
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                <button type="submit" class="btn primary">Salvar situação individual</button>
                <small>Não altera o negócio, o PDF, os valores ou o aceite formal.</small>
            </div>
        </form>
            </div>
        </details>
    @elseif($individualHistory3018 !== [])
        <p>O registro anterior permanece para auditoria. A situação formal, o arquivamento ou a ausência de negócio pode impedir sua aplicação.</p>
    @endif
    @if($individualHistory3018 !== [])
        <details style="margin-top:12px" @if($individualActive3018 !== null) open @endif>
            <summary style="cursor:pointer;font-weight:650">Histórico das decisões individuais</summary>
            @foreach($individualHistory3018 as $individualEntry3018)
                <div style="border-top:1px solid #dce8ea;padding:9px 0;margin-top:5px">
                    <strong>{{ $individualOptions3018[$individualEntry3018['state']] ?? $individualEntry3018['state'] }}</strong>
                    <small style="display:block">{{ $individualEntry3018['actor'] }} · {{ \Carbon\Carbon::parse($individualEntry3018['created_at'], 'UTC')->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</small>
                    <p style="white-space:pre-wrap;margin:4px 0">{{ $individualEntry3018['note'] }}</p>
                </div>
            @endforeach
        </details>
    @endif
</section>
@endif
