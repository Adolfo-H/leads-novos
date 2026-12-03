{{-- EC_DETAIL_LAYOUT_V3022 --}}
{{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}
{{-- EC_CRM_CONFIRMATION_V3012 --}}
{{-- EC_CRM_DECISION_V309 --}}
{{-- EC_CRM_VISIBILITY_V3010 --}}
{{-- EC_INDIVIDUAL_DECISION_V3018 --}}
@php($manualEvidence3018 = \App\Services\Proposals\ProposalIndividualDecisionV3018::active((int)$attachmentProposalId))
@php($crmDecisionEvidence309 = \App\Services\Proposals\ProposalCrmDecisionV309::detail((int)$attachmentProposalId))
@if($crmDecisionEvidence309['mode'] === 'none')
    <div class="card help" style="margin:12px 0"><strong>Sem negócio no HubSpot</strong><p>Confirmado manualmente. A situação atual na listagem é Sem negócio no HubSpot. As classificações, o aceite formal e as conferências anteriores permanecem no histórico.</p></div>
@elseif($crmDecisionEvidence309['mode'] === 'linked' && $crmDecisionEvidence309['external_id'] !== null && preg_match('/^[1-9][0-9]{0,19}$/D', $crmDecisionEvidence309['external_id']) === 1)
    <div class="card help" style="margin:12px 0"><strong>Vínculo confirmado pelo gestor</strong><p>{{ $crmDecisionEvidence309['name'] ?? 'Vínculo a conferir' }} · {{ $crmDecisionEvidence309['stage'] ?? 'Etapa não identificada no espelho' }}. @if($manualEvidence3018 !== null) A decisão individual registrada prevalece sobre esta etapa. @else A etapa fornece uma classificação automática, que pode ser corrigida individualmente. @endif Não comprova aceite de todos os documentos anexados.</p><small>Conferências anteriores por anexo permanecem no histórico e não substituem a escolha do gestor.</small></div>
@elseif($crmDecisionEvidence309['mode'] === 'linked')
    <div class="card help" style="margin:12px 0"><strong>Aguardando vínculo</strong><p>O vínculo registrado não pôde ser validado no espelho local. Confira e confirme novamente a empresa e o negócio. O histórico de conferências foi preservado.</p></div>
@else
@php($ecCommercialV30 = \App\Services\Proposals\ProposalCommercialStatusV30::evidence((int) $attachmentProposalId))
@if($ecCommercialV30)
    <div class="card help" style="margin:12px 0"><h3>Indicação automática pelos anexos: {{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$ecCommercialV30['state']] ?? 'A conferir' }}</h3>
        <p>Conferência automática de anexos (não confirma vínculo) em {{ $ecCommercialV30['checked_at'] ?? '—' }}. @if(!($ecCommercialV30['complete'] ?? false))Leitura parcial. @endif Não comprova que esta proposta específica foi aceita. @if($manualEvidence3018 !== null)<strong>A decisão individual registrada prevalece.</strong>@endif Não altera a situação formal da proposta.</p>
        @if($ecCommercialV30['reason'] ?? null)<p>{{ $ecCommercialV30['reason'] }}</p>@endif
        @foreach($ecCommercialV30['attachments'] ?? [] as $a)
            <p style="margin-top:8px"><b>{{ $a['original_name'] }}</b> · {{ $a['deal_name'] }}<br><small>Anexo {{ $a['file_id'] }} · {{ $a['method'] === 'sha256' ? 'SHA-256 idêntico' : 'Texto e imagem idênticos' }}</small></p>
            @if(ctype_digit((string)config('services.hubspot.portal_id')) && ctype_digit((string)$a['deal_id']))<a class="link" target="_blank" rel="noopener noreferrer" href="https://app.hubspot.com/contacts/{{ config('services.hubspot.portal_id') }}/record/0-3/{{ $a['deal_id'] }}">Abrir negócio no HubSpot</a>@endif
        @endforeach
    </div>
@else
    @include('proposals.attachment-evidence-v29',['attachmentProposalId'=>$attachmentProposalId])
@endif

@endif
