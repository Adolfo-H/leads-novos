@php
    $p3034 = $dossierProposal3034;
    $br3034 = static fn($v) => \App\Services\Proposals\HistoricalProposalReadModel::money($v);
    $dealExternal3034 = (string) $deal->hubspot_id;
    $dealLink3034 = preg_match('/^[1-9][0-9]{0,19}$/D', $dossierPortal3034) === 1 && preg_match('/^[1-9][0-9]{0,19}$/D', $dealExternal3034) === 1
        ? 'https://app.hubspot.com/contacts/'.$dossierPortal3034.'/record/0-3/'.$dealExternal3034 : null;
    $dealAmount3034 = $deal->getAttribute('amount');
    $dealCurrency3034 = strtoupper(trim((string) $deal->getAttribute('currency')));
    $dealValue3034 = is_numeric($dealAmount3034) && $dealCurrency3034 !== ''
        ? ($dealCurrency3034 === 'BRL' ? $br3034($dealAmount3034) : $dealCurrency3034.' '.number_format((float)$dealAmount3034,2,',','.')) : null;
@endphp
<tr data-dossier-deal-v3034="{{ $deal->id }}" @if($p3034) data-dossier-proposal-v3034="{{ $p3034->id }}" @endif>
    @if($p3034 && $p3034->origin === 'imported')
        @include('partials.company-dossier.figma-historical-proposal-v3034',['histProposal'=>$p3034])
    @elseif($p3034)
        @php
            $svc3034 = \App\Services\Proposals\HistoricalProposalReadModel::labels($p3034->service_codes);
            $nums3034 = (array)($p3034->proposal_numbers ?? []);
            $issued3034 = $p3034->issued_on;
            $year3034 = $issued3034 instanceof \DateTimeInterface ? $issued3034->format('Y') : substr((string)$issued3034,0,4);
            $ref3034 = $nums3034 ? implode(' / ',array_map(fn($n) => 'EC '.(preg_match('/^20[0-9]{2}$/D',$year3034) ? $year3034.'/' : '').$n,$nums3034)) : ($p3034->legacy_code ?: 'Rascunho #'.$p3034->id);
            $state3034 = (string)$p3034->getAttribute('hist_effective_status');
            $items3034 = (array)(($p3034->price_snapshot ?? [])['items'] ?? []);
            $onlyRetro3034 = $svc3034 === ['RETROATIVAS'];
        @endphp
        <td><span class="e3034-deal-name">{{ $deal->name ?: $dealExternal3034 }}</span><div class="ecp-name">{{ $ref3034 }}@if((int)$p3034->revision>0) · REV{{ $p3034->revision }}@endif</div>@if((int)$p3034->getAttribute('pending_revisions_v304')>0)<span class="e3034-sub">Revisão em preparação</span>@endif</td>
        <td>@forelse($svc3034 as $code3034)<span class="ecp-service">{{ $dossierNames3034[$code3034] ?? $code3034 }}</span>@empty<span class="e3034-sub">Não identificado</span>@endforelse<span class="e3034-status">{{ \App\Services\Proposals\ProposalCommercialStatusV30::LABELS[$state3034] ?? $state3034 }}</span></td>
        <td>
            @if(!$onlyRetro3034 && $p3034->monthly_final !== null)
                <div class="ecp-money">{{ $br3034($p3034->monthly_final) }}/mês</div>
            @elseif($onlyRetro3034 && $p3034->one_time_final !== null)
                <div class="ecp-money">{{ $br3034($p3034->one_time_final) }}</div><span class="e3034-sub">Pagamento único (total)</span>
            @else<span class="e3034-sub">Valor pendente</span>@endif
            @foreach($items3034 as $code3034 => $item3034)
                @if(($item3034['implementation_state'] ?? '') === 'waived' || ($code3034 === 'LICENCIAMENTO' && $p3034->getAttribute('license_setup_waived')))
                    <span class="e3034-sub">Implantação isenta</span>
                @elseif(($item3034['implementation_state'] ?? '') === 'not_priced')
                    <span class="e3034-sub">Implantação não definida na tabela</span>
                @elseif(is_numeric($item3034['implementation'] ?? null) && (float)$item3034['implementation'] > 0)
                    <span class="e3034-sub">Implantação: {{ $br3034($item3034['implementation']) }}</span>
                @endif
                @if($code3034 === 'RETROATIVAS' && is_numeric($item3034['one_time'] ?? null))<span class="e3034-sub">Retroativas: {{ $br3034($item3034['one_time']) }}</span>@endif
            @endforeach
            @if(!$onlyRetro3034 && is_numeric($p3034->one_time_final) && (float)$p3034->one_time_final > 0)<span class="e3034-sub">Total pontual: {{ $br3034($p3034->one_time_final) }}</span>@endif
            @if($dealValue3034 !== null)<span class="e3034-sub">Valor do negócio (CRM): {{ $dealValue3034 }}</span>@endif
        </td>
    @else
        <td><strong>{{ $deal->name ?: $dealExternal3034 }}</strong></td>
        <td><span class="e3034-sub">Sem proposta vinculada confirmada</span></td>
        <td>@if($dealValue3034 !== null)<div class="ecp-money">{{ $dealValue3034 }}</div><span class="e3034-sub">Valor do negócio (CRM)</span>@else<span class="e3034-sub">Não informado</span>@endif</td>
    @endif
    <td><strong>{{ $deal->stage_label ?: 'Não informada' }}</strong><span class="e3034-status">{{ $deal->is_closed ? ($deal->is_closed_won ? 'Fechado ganho' : 'Encerrado') : 'Em andamento' }}</span></td>
    <td>{{ $deal->last_activity_at?->format('d/m/Y H:i') ?: '—' }}</td>
    <td>
        <div class="e3034-actions">
            @if($p3034)
                <a href="{{ route('proposals.show',$p3034) }}" title="Abrir proposta no Prospector"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h8"/></svg>Ver proposta</a>
                @php
                    $docs3034 = $p3034->documents->filter(fn($doc) => \Illuminate\Support\Facades\Storage::disk('local')->exists((string)$doc->storage_path));
                    $pdfs3034 = $docs3034->filter(fn($doc) => $doc->mime === 'application/pdf' && str_ends_with(strtolower((string)$doc->original_name),'.pdf'));
                @endphp
                @forelse($pdfs3034 as $doc3034)
                    <a class="e3034-pdf" href="{{ route('proposals.document',[$p3034,$doc3034]) }}" title="{{ $doc3034->original_name }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M5 16v4h14v-4"/></svg>{{ $pdfs3034->count() === 1 ? 'Baixar PDF' : ($doc3034->kind === 'consolidated_pdf' ? 'PDF conjunto' : 'PDF '.($dossierNames3034[$doc3034->service] ?? $doc3034->service ?? 'original')) }}</a>
                @empty
                    @if($docs3034->isNotEmpty())
                        @foreach($docs3034 as $doc3034)<a class="e3034-pdf" href="{{ route('proposals.document',[$p3034,$doc3034]) }}" title="{{ $doc3034->original_name }}">Baixar original</a>@endforeach
                    @else<span class="e3034-sub">Sem PDF disponível</span>@endif
                @endforelse
            @endif
            @if($dealLink3034)<a href="{{ $dealLink3034 }}" target="_blank" rel="noopener noreferrer" title="Abrir negócio no HubSpot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M13 5h6v6M19 5l-9 9M19 13v6H5V5h6"/></svg>Abrir negócio</a>@endif
        </div>
    </td>
</tr>
