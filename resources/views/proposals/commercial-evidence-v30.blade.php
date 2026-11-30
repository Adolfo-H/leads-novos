@php($ecCommercialV30 = \App\Services\Proposals\ProposalCommercialStatusV30::evidence((int) $attachmentProposalId))
@if($ecCommercialV30)
    <div class="card help" style="margin:12px 0"><h3>Situação no HubSpot: {{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$ecCommercialV30['state']] ?? 'A conferir' }}</h3>
        <p>Conferência de anexos em {{ $ecCommercialV30['checked_at'] ?? '—' }}. @if(!($ecCommercialV30['complete'] ?? false))Leitura parcial. @endif Não altera a situação formal da proposta.</p>
        @if($ecCommercialV30['reason'] ?? null)<p>{{ $ecCommercialV30['reason'] }}</p>@endif
        @foreach($ecCommercialV30['attachments'] ?? [] as $a)
            <p style="margin-top:8px"><b>{{ $a['original_name'] }}</b> · {{ $a['deal_name'] }}<br><small>Anexo {{ $a['file_id'] }} · {{ $a['method'] === 'sha256' ? 'SHA-256 idêntico' : 'Texto e imagem idênticos' }}</small></p>
            @if(ctype_digit((string)config('services.hubspot.portal_id')) && ctype_digit((string)$a['deal_id']))<a class="link" target="_blank" rel="noopener noreferrer" href="https://app.hubspot.com/contacts/{{ config('services.hubspot.portal_id') }}/record/0-3/{{ $a['deal_id'] }}">Abrir negócio no HubSpot</a>@endif
        @endforeach
    </div>
@else
    @include('proposals.attachment-evidence-v29',['attachmentProposalId'=>$attachmentProposalId])
@endif
