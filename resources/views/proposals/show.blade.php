{{-- EC_PROPOSALS_V27 --}}
<x-proposals.shell title="Proposta comercial" subtitle="Detalhes, valores e documentos preservados por versão.">

@php
    $ecHistoricalRecord = null;
    foreach (get_defined_vars() as $ecHistoricalVar) {
        if ($ecHistoricalVar instanceof \App\Models\EcProposal) { $ecHistoricalRecord = $ecHistoricalVar; break; }
    }
@endphp
@if(auth()->user() instanceof \App\Models\User && auth()->user()->isCommercialManager() && \Illuminate\Support\Facades\Schema::hasTable('ec_proposal_history_metadata') && $ecHistoricalRecord instanceof \App\Models\EcProposal && $ecHistoricalRecord->origin === 'imported')
@include('proposals.historical.show', ['histProposal' => $ecHistoricalRecord])
@else
    {{-- EC_REVISION_GROUP_V304 --}}
    @include('proposals.native-detail-v304')

@endif
</x-proposals.shell>
