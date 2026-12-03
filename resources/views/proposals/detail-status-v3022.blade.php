@php
    $detailTone3022 = match ((string) $detailState3022) {
        'accepted' => 'positive',
        'declined', 'generation_failed' => 'negative',
        'waiting', 'partially_accepted', 'draft', 'pending' => 'attention',
        'presented', 'sent', 'issued', 'imported', 'generating' => 'progress',
        default => 'neutral',
    };
    $detailText3022 = trim((string) $detailLabel3022);
@endphp
<span class="ecpd-status ecpd-status-{{ $detailTone3022 }}" data-detail-status="{{ $detailState3022 }}">{{ $detailText3022 !== '' ? $detailText3022 : 'Situação não identificada' }}</span>
