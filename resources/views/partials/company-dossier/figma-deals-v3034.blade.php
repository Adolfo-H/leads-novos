{{-- EC_DOSSIER_PROPOSALS_V3034 --}}
@php
    $dossierActor3034 = auth()->user();
    $dossierDeals3034 = $e53Deals->take(20);
    $dossierProposals3034 = $dossierActor3034 instanceof \App\Models\User
        ? app(\App\Services\Proposals\DossierProposalReadModelV3034::class)->forDeals($company, $dossierActor3034, $dossierDeals3034->map(fn($d) => (int)$d->id)->values()->all()) : [];
    $dossierPortal3034 = (string) config('services.hubspot.portal_id', '');
    $dossierNames3034 = ['LICENCIAMENTO'=>'Licenciamento','ACOMPANHAMENTO'=>'Acompanhamento','RETROATIVAS'=>'Consultas retroativas','DFE'=>'DF-e','NFSE'=>'NFS-e'];
@endphp
<style>
.ec-dossier-page.e53-dossier .e3034-deals .e3034-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-heading p{margin-top:4px}
.ec-dossier-page.e53-dossier .e3034-deals .e53-table{min-width:990px;font-size:12px;table-layout:auto}
.ec-dossier-page.e53-dossier .e3034-deals .e53-table th{font-weight:650;padding:10px 11px}
.ec-dossier-page.e53-dossier .e3034-deals .e53-table td{padding:13px 11px;vertical-align:top;line-height:1.45}
.ec-dossier-page.e53-dossier .e3034-deals .e53-table td:first-child{width:28%;min-width:180px}
.ec-dossier-page.e53-dossier .e3034-deals .e53-table td:nth-child(3){min-width:155px}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-deal-name{display:block;color:var(--e53-muted);font-size:11px;font-weight:550;margin-bottom:5px;overflow-wrap:anywhere}
.ec-dossier-page.e53-dossier .e3034-deals .ecp-name{font-size:12px;font-weight:750;color:var(--e53-ink);overflow-wrap:anywhere}
.ec-dossier-page.e53-dossier .e3034-deals :is(.ecp-sub,.ecp-service,.e3034-sub){display:block;font-size:11px;color:var(--e53-muted);line-height:1.5;margin-top:3px;overflow-wrap:anywhere}
.ec-dossier-page.e53-dossier .e3034-deals .ecp-service{color:var(--e53-text);font-weight:650}
.ec-dossier-page.e53-dossier .e3034-deals .ecp-money{font-size:14px;font-weight:750;color:var(--e53-teal);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.ec-dossier-page.e53-dossier .e3034-deals .ecp-chip{display:inline-block;background:var(--e53-canvas);color:var(--e53-text);font-size:10px;font-weight:650;padding:4px 7px;border-radius:5px;margin-top:4px}
.ec-dossier-page.e53-dossier .e3034-deals .ecp-chip-pending{background:#fff0d1;color:#825600}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions{display:flex;flex-wrap:wrap;gap:6px;align-items:center;min-width:148px}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions a{display:inline-flex;gap:5px;align-items:center;min-height:32px;padding:6px 9px;border:1px solid var(--e53-line);border-radius:6px;color:var(--e53-teal);font-size:11px;font-weight:650;text-decoration:none;white-space:normal;background:var(--e53-white)}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions a:hover{border-color:var(--e53-teal);background:var(--e53-soft)}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions a:focus-visible{outline:2px solid var(--e53-teal);outline-offset:2px}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions svg{width:14px;height:14px;flex:none}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-status{display:block;margin-top:5px;color:var(--e53-muted);font-size:11px}
.ec-dossier-page.e53-dossier .e3034-deals .e3034-actions .e3034-pdf{color:var(--e53-ink)}
.dark .ec-dossier-page.e53-dossier .e3034-deals .ecp-chip-pending{background:#48351e;color:#f2ca87}
</style>
<article class="e53-panel e53-table-panel e3034-deals" data-dossier-proposals-v3034>
    <div class="e3034-heading">
        <div><h2>Negócios e propostas da empresa</h2><p>Valores das propostas vinculadas, documentos e atalhos do HubSpot.</p></div>
        <span class="e53-chip">{{ $e53Deals->count() }} {{ $e53Deals->count() === 1 ? 'negócio' : 'negócios' }}</span>
    </div>
    <div class="e53-table-wrap" tabindex="0" role="region" aria-label="Negócios e propostas vinculadas">
        <table class="e53-table">
            <thead><tr><th scope="col">Negócio / proposta</th><th scope="col">Serviço / situação</th><th scope="col">Mensalidade / valores</th><th scope="col">Etapa / estado</th><th scope="col">Última atividade</th><th scope="col">Ações</th></tr></thead>
            <tbody>
                @forelse($dossierDeals3034 as $deal)
                    @php($dossierRows3034 = $dossierProposals3034[(int)$deal->id] ?? [null])
                    @foreach($dossierRows3034 as $dossierProposal3034)
                        @include('partials.company-dossier.figma-deal-row-v3034')
                    @endforeach
                @empty
                    <tr><td class="e53-empty" colspan="6">Nenhum negócio relacionado à empresa no espelho local.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="e53-caption">Somente propostas não arquivadas da versão atual com vínculo confirmado à empresa e ao negócio. Valores históricos preservados; valores do negócio refletem o espelho HubSpot. Negócios sem proposta confirmada continuam visíveis. Empresas secundárias não herdam o CNPJ de outras empresas.</p>
    @if($e53Deals->count()>20)<p class="e53-caption">Exibindo os 20 primeiros negócios de {{ $e53Deals->count() }}, conforme o limite atual do dossiê.</p>@endif
</article>
