{{-- V30.38c: rendered only for an explicitly matched account or the accounts filter. --}}
@if($rowUser3038c)
    @if($rowUser3038c->isAccessRemoved())
        <span class="ec-access-v60__no-actions">Acesso removido</span>
    @elseif((int)$rowUser3038c->id === (int)auth()->id() || mb_strtolower(trim($rowUser3038c->email)) === mb_strtolower(trim((string)config('access_requests.approver_email'))))
        <span class="ec-access-v60__no-actions">Administrador protegido</span>
    @else
        <button type="button" class="ec-access-v60__action-reject" data-ec-remove-user-v3038c
            data-remove-url="{{ route('access.users.remove-v3038', $rowUser3038c) }}"
            data-remove-name="{{ $rowUser3038c->name }}" data-remove-email="{{ $rowUser3038c->email }}">Remover acesso</button>
    @endif
@endif
