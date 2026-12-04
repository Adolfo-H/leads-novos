{{-- EC_ONEDRIVE_V3030 --}}
@if(\App\Services\Proposals\ProposalOneDriveV3030::eligible($proposal))
    @php
        $copyEvent3030 = \Illuminate\Support\Facades\DB::table('ec_proposal_events')->where('proposal_id', $proposal->id)->whereIn('event', [\App\Services\Proposals\ProposalOneDriveV3030::COPIED, \App\Services\Proposals\ProposalOneDriveV3030::FAILED])->orderByDesc('id')->first(['event','metadata']);
        $copyMeta3030 = $copyEvent3030 ? (json_decode((string) $copyEvent3030->metadata, true) ?: []) : [];
        $copyDone3030 = $copyEvent3030?->event === \App\Services\Proposals\ProposalOneDriveV3030::COPIED;
    @endphp
    <section class="ecp-panel" aria-label="Cópia OneDrive" data-onedrive-v3030>
        <div class="ecp-head"><h2>OneDrive — cópia da proposta</h2><span class="ecp-chip">{{ $copyDone3030 ? 'Cópia registrada' : ($copyEvent3030 ? 'Pendente' : 'Ainda não copiada') }}</span></div>
        <p class="ecp-sub">PDF oficial preservado no Prospector. A cópia é gravada em PROPOSTAS APRESENTADAS, na pasta da empresa; não altera a emissão nem o HubSpot.</p>
        @if($copyDone3030)
            <p class="ecp-sub ecp-spaced">Última cópia: {{ $copyMeta3030['folder'] ?? '' }} · {{ count((array) ($copyMeta3030['files'] ?? [])) }} PDF(s) conferidos.</p>
        @elseif($copyEvent3030)
            <p class="ecp-note ecp-spaced">Cópia pendente. Confira se o OneDrive está acessível e use o botão abaixo.</p>
        @endif
        @if($canManage && config('proposal_onedrive_v3030.enabled'))
            <form method="POST" action="{{ route('proposals.onedrive-v3030', $proposal) }}" style="margin-top:12px">@csrf<button class="ecp-btn" type="submit">{{ $copyDone3030 ? 'Conferir / copiar novamente' : 'Copiar PDF para o OneDrive' }}</button></form>
        @elseif(!config('proposal_onedrive_v3030.enabled'))
            <p class="ecp-sub ecp-spaced">Integração de pasta local não habilitada neste servidor.</p>
        @endif
    </section>
@endif
