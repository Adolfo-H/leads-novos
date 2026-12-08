{{-- E09 · Manutenção de CNAEs APENAS da matriz, usando ações existentes. --}}
<section class="e53-screen" x-show="dossierTab === 'cnaes'" x-cloak aria-label="Atividades econômicas">
    <h2 class="e53-section-title">Atividade principal</h2>
    <article class="e53-panel e53-cnae-main rd02-cnae-main">
        @if ($this->primaryCnae)
            <span class="e53-chip e53-chip--green">Principal</span>
            <h3>{{ $this->primaryCnae->code }}</h3>
            <p>{{ $this->primaryCnae->description ?: 'Sem descrição' }}</p>
        @else
            <h3>Não há CNAE principal cadastrado</h3>
            <p>Selecione uma atividade secundária como principal ou adicione um novo CNAE.</p>
        @endif
    </article>

    <article class="e53-panel e53-table-panel" x-data="{ rd02CnaeQuery: '', rd02Normalize(value) { return String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); } }">
        <div class="rd02-cnae-heading">
            <h2>Atividades secundárias</h2>
            <label class="rd02-local-search"><span>Buscar na lista</span><input type="search" x-model="rd02CnaeQuery" placeholder="Código ou descrição" autocomplete="off" aria-label="Filtrar CNAEs já exibidos"></label>
        </div>
        <p class="rd02-help">Busca local nesta lista. Não altera o cadastro nem consulta a Receita.</p>
        <div class="e53-table-wrap"><table class="e53-table"><thead><tr><th>Código</th><th>Descrição</th><th>Ações</th></tr></thead><tbody>
            @forelse ($this->secondaryCnaes as $cnae)
                <tr wire:key="e53-cnae-{{ $cnae->id }}" data-rd02-cnae="{{ $cnae->code }} {{ $cnae->description }}" x-show="rd02Normalize($el.dataset.rd02Cnae).includes(rd02Normalize(rd02CnaeQuery.trim()))">
                    <td><strong>{{ $cnae->code }}</strong></td>
                    <td>{{ $cnae->description ?: 'Sem descrição' }}</td>
                    <td class="e53-cnae-actions">@can('manageData', $company)<button type="button" class="e53-text-link" wire:click="makeCnaePrimary({{ $cnae->id }})" wire:loading.attr="disabled">Tornar principal</button><span>·</span><button type="button" class="e53-text-link e53-text-link--danger" x-on:click="e53DeleteCnae = {{ (int) $cnae->id }}; e53DeleteCnaeLabel=@js($cnae->code)">Remover</button>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="3" class="e53-empty">Nenhuma atividade secundária cadastrada na matriz.</td></tr>
            @endforelse
        </tbody></table></div>
        <p class="rd02-help" x-show="rd02CnaeQuery.trim() !== '' && !Array.from($el.parentElement.querySelectorAll('[data-rd02-cnae]')).some(row => rd02Normalize(row.dataset.rd02Cnae).includes(rd02Normalize(rd02CnaeQuery.trim())))" x-cloak role="status">Nenhuma atividade corresponde à busca local.</p>
    </article>

    <div class="e53-origin-note"><strong>Escopo da manutenção</strong><p>Esta aba administra os CNAEs do estabelecimento de referência (matriz). O consolidado de outras unidades permanece em Empresa &amp; grupo.</p></div>
</section>
