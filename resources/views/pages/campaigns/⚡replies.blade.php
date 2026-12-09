<?php

use App\Models\EmailCampaignReply;
use App\Models\EmailCampaignSuppression;
use App\Models\EmailCampaignTestMessage;
use App\Models\User;
use App\Services\Campaigns\CampaignImapHealth;
use App\Services\Campaigns\CampaignInboundNoticeFilter;
use App\Services\Campaigns\CampaignInboundReplyReview;
use App\Services\Campaigns\CampaignReplyReader;
use App\Services\Campaigns\CampaignResponseFeed;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    // EC_RESPONSES_V23_REPLIES: unified inbox is the default; filters remain intact.
    public string $kind = 'all';

    public ?int $selectedId = null;

    public ?int $reviewNoticeId = null;

    public string $search = '';

    // EC_REPLY_MAILBOX_V2_3: read-only linked notices.
    public ?int $noticeBodyId = null;

    public ?string $noticeBody = null;

    public function mount(): void
    {
        $this->ensureManager();
        $id = filter_var(request()->query('resposta'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (is_int($id) && EmailCampaignReply::query()->whereKey($id)->exists()) {
            $this->openCommercialReply($id);
        }
    }

    public function openCommercialReply(int $id): void
    {
        $this->chooseKind('commercial');
        $this->open($id);
    }

    public function readNoticeBody(int $id, CampaignReplyReader $reader): void
    {
        $this->ensureNoticeManager();
        $this->noticeBodyId = null;
        $this->noticeBody = null;
        $this->resetErrorBag('reply');
        $this->noticeBody = $reader->readNotice($id);
        $this->noticeBodyId = $id;
    }

    private function ensureManager(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ($user->isCommercialManager() || $user->isCommercialSeller()), 403);
    }

    public function chooseKind(string $kind): void
    {
        $this->ensureManager();
        abort_unless(in_array($kind, ['all', 'commercial', 'pilot', 'suppressed', 'notices'], true), 422);
        $this->kind = $kind;
        $this->selectedId = null;
        $this->reviewNoticeId = null;
        $this->noticeBodyId = null;
        $this->noticeBody = null;
        $this->resetPage('replyPage');
        $this->resetPage('noticePage');
        $this->resetPage('paginaRespostas');
        $this->resetPage('unsubscribedPage');
        unset($this->selected, $this->conversations);
    }

    public function updatedSearch(): void
    {
        $this->ensureManager();
        $this->search = mb_substr(trim($this->search), 0, 100);
        $this->resetPage('replyPage');
        $this->resetPage('noticePage');
        $this->resetPage('paginaRespostas');
        $this->resetPage('unsubscribedPage');
        $this->selectedId = null;
        $this->reviewNoticeId = null;
        $this->noticeBodyId = null;
        $this->noticeBody = null;
        unset($this->selected, $this->conversations, $this->inboundNotices);
    }

    /** @return LengthAwarePaginator<int, EmailCampaignSuppression> */
    #[Computed]
    public function unsubscribed(): LengthAwarePaginator
    {
        $this->ensureManager();
        $term = mb_substr(trim($this->search), 0, 100);
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        return EmailCampaignSuppression::query()
            ->where('reason', 'unsubscribe')
            ->when($term !== '', static fn ($q) => $q->where('normalized_email', 'like', '%'.$escaped.'%'))
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'unsubscribedPage');
    }

    public function changeUnsubscribedPage(int $page): void
    {
        $this->ensureManager();
        $this->setPage(max(1, min(100000, $page)), 'unsubscribedPage');
        unset($this->unsubscribed);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function imapStatus(): array
    {
        $this->ensureManager();

        return app(CampaignImapHealth::class)->snapshot();
    }

    public function refreshImapStatus(): void
    {
        $this->ensureManager();
        unset($this->imapStatus);
    }

    /** Only a manager can change the commercial response history. */
    private function ensureNoticeManager(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->isCommercialManager(), 403);
    }

    public function requestNoticeReview(int $noticeId): void
    {
        $this->ensureNoticeManager();
        abort_unless(CampaignInboundNoticeFilter::query()
            ->where('id', $noticeId)
            ->where('notice_type', 'reply_needs_review')
            ->whereIn('link_method', ['sender_only', 'reference_exact'])
            ->exists(), 404);
        $this->reviewNoticeId = $noticeId;
        $this->resetErrorBag();
    }

    public function cancelNoticeReview(): void
    {
        $this->ensureNoticeManager();
        $this->reviewNoticeId = null;
        $this->resetErrorBag();
    }

    public function confirmNoticeHuman(CampaignInboundReplyReview $review): void
    {
        $this->ensureNoticeManager();
        abort_if($this->reviewNoticeId === null, 422);
        $noticeId = $this->reviewNoticeId;
        $address = (string) DB::table('email_campaign_inbound_notices')
            ->where('id', $noticeId)->value('from_email');
        $confirmed = $review->confirm($noticeId, (int) auth()->id());
        $this->reviewNoticeId = null;
        unset($this->inboundNotices, $this->conversations, $this->selected);
        if (! $confirmed) {
            $this->addError('noticeReview', 'Não foi possível confirmar esta mensagem. Confira a associação e tente novamente.');

            return;
        }
        $this->kind = 'commercial';
        $this->search = $address;
        $this->selectedId = null;
        $this->resetPage('replyPage');
        $this->resetPage('noticePage');
        session()->flash('noticeReviewSuccess', 'Resposta humana confirmada. Ela agora aparece nas respostas comerciais e não receberá novo follow-up automático.');
    }

    #[Computed]
    public function conversations(): LengthAwarePaginator
    {
        $this->ensureManager();
        // Escape de curingas SQL para que a busca seja literal, inclusive em e-mails.
        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr(trim($this->search), 0, 100));
        if ($this->kind === 'pilot') {
            return EmailCampaignTestMessage::query()
                ->whereNotNull('replied_at')
                ->when($term !== '', static function ($query) use ($term): void {
                    $query->where(static function ($filter) use ($term): void {
                        $filter->where('test_to', 'like', '%'.$term.'%')
                            ->orWhere('reply_subject', 'like', '%'.$term.'%');
                    });
                })
                ->with('campaign')
                ->orderByDesc('replied_at')->paginate(14, ['*'], 'replyPage');
        }

        return EmailCampaignReply::query()
            ->when($term !== '', static function ($query) use ($term): void {
                $query->where(static function ($filter) use ($term): void {
                    $filter->where('from_email', 'like', '%'.$term.'%')
                        ->orWhere('subject', 'like', '%'.$term.'%')
                        ->orWhere('mailbox', 'like', '%'.$term.'%');
                });
            })
            ->with(['campaign', 'recipient'])
            ->orderByDesc('received_at')->paginate(14, ['*'], 'replyPage');
    }

    /** @return LengthAwarePaginator<int, object> */
    #[Computed]
    public function inboundNotices(): LengthAwarePaginator
    {
        $this->ensureManager();
        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr(trim($this->search), 0, 100));

        return CampaignInboundNoticeFilter::query()
            ->when($term !== '', static function (Builder $query) use ($term): void {
                $query->where(static function (Builder $filter) use ($term): void {
                    $filter->where('from_email', 'like', '%'.$term.'%')
                        ->orWhere('subject', 'like', '%'.$term.'%')
                        ->orWhere('mailbox', 'like', '%'.$term.'%');
                });
            })
            ->orderByDesc('received_at')
            ->paginate(14, ['*'], 'noticePage');
    }

    /** @return array{total:int,human:int,useful:int} */
    #[Computed]
    public function globalResponseTotals(): array
    {
        $this->ensureManager();

        return app(CampaignResponseFeed::class)->globalTotals();
    }

    /** @return LengthAwarePaginator<int, object> */
    #[Computed]
    public function allResponses(): LengthAwarePaginator
    {
        $this->ensureManager();

        return app(CampaignResponseFeed::class)->paginate(
            null, $this->search, $this->getPage('paginaRespostas'), 14,
        );
    }

    #[Computed]
    public function selected(): EmailCampaignReply|EmailCampaignTestMessage|null
    {
        $this->ensureManager();
        if ($this->selectedId === null) {
            return null;
        }

        return $this->kind === 'pilot'
            ? EmailCampaignTestMessage::query()->whereNotNull('replied_at')->with('campaign')->find($this->selectedId)
            : EmailCampaignReply::query()->with(['campaign', 'recipient'])->find($this->selectedId);
    }

    public function open(int $id): void
    {
        $this->ensureManager();
        $exists = $this->kind === 'pilot'
            ? EmailCampaignTestMessage::query()->whereNotNull('replied_at')->whereKey($id)->exists()
            : EmailCampaignReply::query()->whereKey($id)->exists();
        abort_unless($exists, 404);
        $this->selectedId = $id;
        unset($this->selected);
        $this->resetErrorBag();
    }

    public function loadBody(CampaignReplyReader $reader): void
    {
        $this->ensureManager();
        abort_if($this->selectedId === null, 422);
        if ($this->kind === 'pilot') {
            $reader->readPilotReply($this->selectedId);
        } else {
            $reader->readCampaignReply($this->selectedId);
        }
        unset($this->selected);
    }
};
?>
<div class="ecm6-page ecm7-page ec21-page ec22-page ec21-replies ec22-replies ec69-replies" data-ec-redesign="campaigns-replies" data-ec69-replies="M07-V69" data-ec21-screen="replies" data-ec22-screen="replies" wire:poll.90s>
    <header class="ec21-module-header"><div><span class="ec22-kicker">CAMPANHAS / RESPOSTAS</span><h1>Caixa de respostas</h1><p>Conversas das campanhas, organizadas por categoria e data de recebimento.</p></div><span class="ec21-status">Respostas registradas</span></header>
    @include('campaigns.module-nav')
    {{-- EC_CAMPAIGNS_UNIFIED_V90 --}}
    @include('campaigns.workspace-context')
    @include('campaigns.replies-health')
    @include('campaigns.inbound-notices-style')
    @if (session()->has('noticeReviewSuccess'))
        <div class="ec-v22" role="status"><div class="ec-v22-alert">{{ session('noticeReviewSuccess') }}</div></div>
    @endif
    <section class="ec69-reply-filter-card" aria-label="Encontre uma conversa">
        <h2>Encontre uma conversa</h2>
        <div class="ec69-reply-filter-grid">
            <label class="ec69-filter-field">
                <span>Pesquisa</span>
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="Remetente ou assunto" maxlength="100" autocomplete="off" aria-label="Buscar respostas">
                <small>Pesquise pelo e-mail, caixa de recebimento ou assunto (testes: remetente e assunto).</small>
            </label>
            <div class="ec69-filter-field">
                <span>Categoria</span>
                <div class="ec69-reply-categories" role="group" aria-label="Tipo de resposta">
                    <button type="button" wire:click="chooseKind('all')" class="{{ $kind === 'all' ? 'is-active' : '' }}" aria-pressed="{{ $kind === 'all' ? 'true' : 'false' }}">Todas</button>
                    <button type="button" wire:click="chooseKind('commercial')" class="{{ $kind === 'commercial' ? 'is-active' : '' }}" aria-pressed="{{ $kind === 'commercial' ? 'true' : 'false' }}">Comerciais</button>
                    <button type="button" wire:click="chooseKind('notices')" class="{{ $kind === 'notices' ? 'is-active' : '' }}" aria-pressed="{{ $kind === 'notices' ? 'true' : 'false' }}">Retornos úteis</button>
                    <button type="button" wire:click="chooseKind('pilot')" class="{{ $kind === 'pilot' ? 'is-active' : '' }}" aria-pressed="{{ $kind === 'pilot' ? 'true' : 'false' }}">Respostas de teste</button>
                </div>
                <button type="button" wire:click="chooseKind('suppressed')" class="{{ $kind === 'suppressed' ? 'is-active' : '' }}" aria-pressed="{{ $kind === 'suppressed' ? 'true' : 'false' }}">Descadastrados</button>
                <small>Somente respostas vinculadas a campanhas</small>
            </div>
        </div>
    </section>
    {{-- EC77_REPLIES: filtros de respostas e opt-out no mesmo módulo, sem remover os dados históricos. --}}
    @if ($kind === 'all')
        @include('campaigns.responses-combined-global')
        <div class="ec-v22" style="margin-top:14px"><p>Diagnósticos internos ficam separados das métricas comerciais.</p><button type="button" class="ec-v23-link-button" wire:click="chooseKind('pilot')">Ver respostas de teste ({{ \App\Models\EmailCampaignTestMessage::query()->whereNotNull('replied_at')->count() }})</button></div>
    @elseif ($kind === 'notices')
        @error('reply')<p role="alert" class="ec-v22-alert">{{ $message }}</p>@enderror
        @include('campaigns.inbound-notices-global')
    @elseif ($kind === 'suppressed')
        @include('campaigns.unsubscribed')
    @else
    @php
        $ec90ReplyCompanies = $kind === 'commercial'
            ? app(\App\Services\Campaigns\CampaignReplyCompany::class)->forReplies($this->conversations->items())
            : [];
    @endphp
    <div class="ec21-inbox">
        <section class="ec21-panel ec21-inbox-list" aria-label="Conversas recebidas">
            <div class="ec21-panel-heading"><div><h3>Respostas recebidas</h3><p>{{ number_format($this->conversations->total(), 0, ',', '.') }} resultado(s)</p></div><span class="ec21-counter">{{ $this->conversations->total() }}</span></div>
            <div class="ec21-inbox-items">
                @forelse ($this->conversations as $entry)
                    @php
                        $sender = $kind === 'pilot' ? (string) $entry->test_to : (string) $entry->from_email;
                        $subject = $kind === 'pilot' ? (string) ($entry->reply_subject ?: 'Resposta ao teste') : (string) ($entry->subject ?: 'Sem assunto');
                        $when = $kind === 'pilot' ? $entry->replied_at : $entry->received_at;
                    @endphp
                    <button type="button" wire:key="ec21-reply-{{ $kind }}-{{ $entry->id }}" wire:click="open({{ $entry->id }})" class="ec21-inbox-item {{ $selectedId === $entry->id ? 'is-selected' : '' }}" aria-pressed="{{ $selectedId === $entry->id ? 'true' : 'false' }}"><span class="ec21-avatar">{{ mb_strtoupper(mb_substr($sender ?: '?', 0, 1)) }}</span><span class="ec21-inbox-copy"><strong>{{ $sender }}</strong><span>{{ $subject }}</span><small>Recebido em: {{ $kind === 'pilot' ? \App\Services\Campaigns\CampaignReplyMailbox::testMailboxLabel($entry) : ($entry->mailbox ?: 'Não registrada') }}</small><small>Campanha: {{ $entry->campaign?->name ?: ('#'.(string) $entry->email_campaign_id.' · cadastro indisponível') }}</small>@if($kind === 'commercial')@if(isset($ec90ReplyCompanies[(int)$entry->id]))<small class="ec90-reply-company">{{ $ec90ReplyCompanies[(int)$entry->id]['label'] }}</small>@endif @endif</span><time datetime="{{ $when?->toIso8601String() }}">{{ $when?->format('d/m H:i') }}</time></button>
                @empty
                    <div class="ec21-inbox-empty"><span aria-hidden="true">✉</span><h3>{{ $search !== '' ? 'Nenhuma conversa encontrada' : 'Nenhuma resposta nesta categoria' }}</h3><p>{{ $search !== '' ? 'Tente outro e-mail ou assunto.' : 'Quando uma pessoa responder, a conversa vinculada aparecerá aqui.' }}</p></div>
                @endforelse
            </div>
            @if ($this->conversations->hasPages())<div class="ec21-pagination">{{ $this->conversations->links() }}</div>@endif
        </section>
        <section class="ec21-panel ec21-inbox-message" aria-label="Mensagem selecionada">
            @if ($this->selected)
                @php
                    $entry = $this->selected;
                    $test = $kind === 'pilot';
                    $sender = $test ? (string) $entry->test_to : (string) $entry->from_email;
                    $body = $test ? $entry->reply_body_text : $entry->body_text;
                    $subject = $test ? $entry->reply_subject : $entry->subject;
                    $when = $test ? $entry->replied_at : $entry->received_at;
                    $ec90SelectedCompanies = $test ? [] : app(\App\Services\Campaigns\CampaignReplyCompany::class)->forReplies([$entry]);
                    $ec90Company = $ec90SelectedCompanies[(int)$entry->id] ?? null;
                @endphp
                <header class="ec21-reader-heading"><div><span class="ec21-eyebrow">MENSAGEM RECEBIDA</span><h3>{{ $subject ?: 'Sem assunto' }}</h3><p>Campanha vinculada: <strong>{{ $entry->campaign?->name ?: ('#'.(string) $entry->email_campaign_id.' · não localizada') }}</strong>@if($entry->campaign) <a href="{{ route('campaigns.index') }}" wire:navigate>Ver campanhas</a> @endif</p></div><span class="ec21-tag">{{ $test ? 'Resposta de teste' : 'Comercial' }}</span></header>
                <div class="ec21-reader-person"><span class="ec21-avatar">{{ mb_strtoupper(mb_substr($sender ?: '?', 0, 1)) }}</span><div><strong>{{ $sender }}</strong><small>Recebido em: {{ $test ? \App\Services\Campaigns\CampaignReplyMailbox::testMailboxLabel($entry) : ($entry->mailbox ?: 'Não registrada') }}</small>
                    @php $ecReplySentBy = $test ? \App\Services\Campaigns\CampaignReplyMailbox::dedicatedTestAddress((string) $entry->message_id, (int) $entry->email_campaign_id) : ($entry->recipient?->getAttribute('sender_address') ?: $entry->campaign?->from_address); @endphp
                    @if ($ecReplySentBy)<small>Envio original: {{ $ecReplySentBy }}</small>@endif</div><time datetime="{{ $when?->toIso8601String() }}">{{ $when?->format('d/m/Y H:i') }}</time></div>
                @if ($ec90Company !== null)
                    <div class="ec90-reply-context" aria-label="Empresa do remetente">
                        <strong>{{ $ec90Company['label'] }}</strong>
                        <small>{{ $ec90Company['origin'] }} · vínculo de origem, sem inferir CNPJ pelo nome</small>
                        <div class="ec90-reply-actions">
                            @if($ec90Company['dossier_url'])<a href="{{ $ec90Company['dossier_url'] }}" target="_blank" rel="noopener noreferrer">Abrir dossiê da empresa</a>@endif
                            @if($ec90Company['hubspot_url'])<a href="{{ $ec90Company['hubspot_url'] }}" target="_blank" rel="noopener noreferrer">Abrir empresa no HubSpot</a>@endif
                            @if(!$ec90Company['dossier_url'] && !$ec90Company['hubspot_url'])<small>Sem vínculo confiável para abrir dossiê; confira o cadastro de origem.</small>@endif
                        </div>
                    </div>
                @endif
                @error('reply')<div role="alert" class="ec21-note">{{ $message }}</div>@enderror
                @if ($body !== null)
                    @php
                        $chunks = preg_split('/(?=^\s*(?:-{4,}|De:\s|From:\s|Em\s.+escreveu:|On\s.+wrote:))/mi', (string) $body, 2);
                        $replyText = trim((string) ($chunks[0] ?? $body));
                        $previousThread = (string) ($chunks[1] ?? '');
                        if ($replyText === '') { $replyText = (string) $body; $previousThread = ''; }
                    @endphp
                    <div class="ec21-message-sheet"><span class="ec21-eyebrow">RESPOSTA</span><pre>{{ $replyText }}</pre></div>
                    @if ($previousThread !== '')<details class="ec21-history"><summary>Ver histórico citado no e-mail</summary><pre>{{ $previousThread }}</pre></details>@endif
                    <div class="ec21-note"><span aria-hidden="true">ⓘ</span><p>Texto armazenado de forma criptografada. Nenhum HTML remoto ou anexo é carregado.</p></div>
                @else
                    <div class="ec21-inbox-empty"><span aria-hidden="true">✉</span><h3>Mensagem pronta para consulta</h3><p>Abra apenas esta resposta pela identificação IMAP; não importamos sua caixa pessoal inteira.</p><button type="button" class="ec21-primary" wire:click="loadBody" wire:loading.attr="disabled" wire:target="loadBody">Ler mensagem completa</button><span wire:loading wire:target="loadBody">Consultando IMAP...</span></div>
                @endif
                <div class="ec21-reader-actions"><a class="ec21-outline" href="{{ route('campaigns.index') }}" wire:navigate>← Ver campanhas</a><a class="ec21-outline" href="{{ route('campaigns.replies') }}" wire:navigate>Ver outras respostas</a></div>
                @error('reply') <p class="ec21-error" role="alert">{{ $message }}</p> @enderror
            @else
                <div class="ec21-inbox-empty ec21-inbox-placeholder"><span aria-hidden="true">↩</span><h3>Selecione uma conversa</h3><p>Abra uma resposta à esquerda para conferir assunto, remetente e mensagem recebida.</p></div>
            @endif
        </section>
    </div>
    @endif
</div>
