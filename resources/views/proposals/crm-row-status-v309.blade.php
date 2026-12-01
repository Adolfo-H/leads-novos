{{-- EC_EXCLUSIVE_NO_HUBSPOT_V3014 --}}
{{-- EC_CRM_LABEL_V3011 --}}
{{-- EC_CRM_CONFIRMATION_V3012 --}}
@php
    $crmState3012 = $crmContext3012['state'] ?? 'unlinked';
    $crmHint3012 = \App\Services\Proposals\ProposalCrmLinkLabelV3011::HINTS[$crmState3012];
    if ($crmState3012 === 'linked' && !empty($crmContext3012['stage'])) {
        $crmHint3012 .= ' · '.$crmContext3012['stage'];
    }
@endphp
@if($crmState3012 !== 'none')
<span data-crm-link-state="{{ $crmState3012 }}" title="{{ $crmHint3012 }}" style="display:block;margin-top:5px;font-size:12px;line-height:1.35;font-weight:600;white-space:normal;color:{{ match($crmState3012) {'linked'=>'var(--ec-teal,#00877b)','pending'=>'#946200',default=>'var(--ec-muted,#61717e)'} }}">{{ \App\Services\Proposals\ProposalCrmLinkLabelV3011::LABELS[$crmState3012] }}</span>
@endif
