<?php

namespace App\Services\Campaigns;

use App\Mail\ProspectorCampaignMessage;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailCampaignSuppression;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use LogicException;

final class CampaignManager
{
    /**
     * @param  array{name:string,subject:string,body:string}  $fields
     * @param  list<string>  $keys
     */
    public function saveDraft(User $user, array $fields, array $keys, ?EmailCampaign $existing = null): EmailCampaign
    {
        abort_unless($user->isCommercialManager(), 403);
        if ($existing !== null && $existing->status !== 'draft') {
            throw ValidationException::withMessages(['campaign' => 'Somente rascunhos podem ser editados.']);
        }

        $importKeys = array_values(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'import:')));
        $candidates = $importKeys === []
            ? app(CampaignAudience::class)->resolve($keys)
            : app(CampaignAudience::class)->resolve($keys, (int) $user->id);
        if (array_diff($importKeys, array_column($candidates, 'source_key')) !== []) {
            throw ValidationException::withMessages(['recipients' => 'Há destinatários importados sem revisão válida ou duplicados. Revise a seleção.']);
        }
        if ($candidates === []) {
            throw ValidationException::withMessages(['recipients' => 'Selecione ao menos um contato com e-mail válido.']);
        }
        if (count(array_filter($candidates, static fn (array $r): bool => ! $r['suppressed'])) === 0) {
            throw ValidationException::withMessages(['recipients' => 'Todos os endereços selecionados estão bloqueados para campanhas.']);
        }

        $existingId = $existing?->getKey();

        return DB::transaction(static function () use ($user, $fields, $candidates, $existingId): EmailCampaign {
            $gate = DB::table('email_campaign_dispatch_gates')
                ->where('id', 1)
                ->lockForUpdate()
                ->first();
            if ($gate === null) {
                throw new LogicException('Campaign dispatch quota gate is missing.');
            }

            if (count($candidates) > CampaignRecipientCapacityV3040::limit()) {
                throw ValidationException::withMessages(['recipients' => 'A capacidade da campanha mudou. Confira a seleção.']);
            }

            $campaign = $existingId === null
                ? new EmailCampaign
                : EmailCampaign::query()
                    ->whereKey($existingId)
                    ->lockForUpdate()
                    ->firstOrFail();

            if ($existingId !== null && $campaign->status !== 'draft') {
                throw ValidationException::withMessages(['campaign' => 'Somente rascunhos podem ser editados.']);
            }

            $campaign->fill([
                'name' => trim($fields['name']),
                'subject' => trim($fields['subject']),
                'body' => trim($fields['body']),
                'status' => 'draft',
                'from_address' => (string) config('campaign_mail.from_address'),
                'from_name' => (string) config('campaign_mail.from_name'),
                'reply_to' => (string) config('campaign_mail.reply_to'),
                'created_by' => $campaign->created_by ?? $user->id,
            ]);
            $campaign->save();

            $existingRecipients = EmailCampaignRecipient::query()
                ->where('email_campaign_id', $campaign->id)
                ->lockForUpdate()
                ->get();
            $byStableKey = $existingRecipients->keyBy(
                static fn (EmailCampaignRecipient $recipient): string => (string) $recipient->source_key
                    ."\0".$recipient->normalized_email
            );
            $byEmail = $existingRecipients->keyBy('normalized_email');
            $selectedIds = [];

            foreach ($candidates as $candidate) {
                $recipient = $byStableKey->get(
                    $candidate['source_key']."\0".$candidate['normalized_email']
                ) ?? $byEmail->get($candidate['normalized_email']);

                if ($recipient === null) {
                    $recipient = EmailCampaignRecipient::query()->create([
                        'email_campaign_id' => $campaign->id,
                        'source_key' => $candidate['source_key'],
                        'email' => $candidate['email'],
                        'normalized_email' => $candidate['normalized_email'],
                        'contact_name' => $candidate['contact_name'],
                        'company_name' => $candidate['company_name'],
                        'job_title' => $candidate['job_title'],
                        'status' => $candidate['suppressed'] ? 'suppressed' : 'pending',
                    ]);
                } else {
                    $attributes = [
                        'source_key' => $candidate['source_key'],
                        'email' => $candidate['email'],
                        'normalized_email' => $candidate['normalized_email'],
                        'contact_name' => $candidate['contact_name'],
                        'company_name' => $candidate['company_name'],
                        'job_title' => $candidate['job_title'],
                    ];

                    if (! $candidate['suppressed']) {
                        $attributes['excluded_from_sequences_at'] = null;
                    }

                    if (
                        $candidate['suppressed']
                        && in_array($recipient->status, ['pending', 'reserved'], true)
                    ) {
                        $attributes['status'] = 'suppressed';
                        $attributes['reserved_at'] = null;
                        $attributes['reservation_token'] = null;
                    }

                    $recipient->forceFill($attributes)->save();
                }

                // Chaves textuais para a tipagem do Builder; o Laravel usa apenas os valores inteiros.
                $selectedIds['recipient:'.$recipient->id] = (int) $recipient->id;
            }

            $removedRecipients = EmailCampaignRecipient::query()
                ->where('email_campaign_id', $campaign->id)
                ->whereIntegerNotInRaw('id', $selectedIds);
            $removedRecipients->whereNull('excluded_from_sequences_at')
                ->update(['excluded_from_sequences_at' => now('UTC')]);

            EmailCampaignRecipient::query()
                ->where('email_campaign_id', $campaign->id)
                ->whereIntegerNotInRaw('id', $selectedIds)
                ->whereIn('status', ['pending', 'reserved'])
                ->update([
                    'status' => 'canceled',
                    'reserved_at' => null,
                    'reservation_token' => null,
                ]);

            return $campaign;
        });
    }

    /**
     * EC_PROSPECTING_DRAFT_UNCAPPED_V1: rascunho de prospecção com o público
     * completo, independentemente de CAMPAIGN_MAIL_MAX_RECIPIENTS e do SMTP.
     * Apenas a consulta de elegíveis produz destinatários; não inicia disparos.
     * O dispatcher e o job de envio preservam as cotas globais de 24 horas.
     *
     * @param  array{name:string,subject:string,body:string}  $fields
     */
    public function saveProspectingDraft(User $user, array $fields, Builder $eligibleQuery): EmailCampaign
    {
        abort_unless($user->isCommercialManager(), 403);

        return DB::transaction(static function () use ($user, $fields, $eligibleQuery): EmailCampaign {
            // Mesma trava de consistência usada pelo saveDraft tradicional.
            $gate = DB::table('email_campaign_dispatch_gates')
                ->where('id', 1)->lockForUpdate()->first();
            if ($gate === null) {
                throw new LogicException('Campaign dispatch quota gate is missing.');
            }

            $campaign = new EmailCampaign;
            $campaign->fill([
                'name' => trim($fields['name']),
                'subject' => trim($fields['subject']),
                'body' => trim($fields['body']),
                'status' => 'draft',
                'from_address' => (string) config('campaign_mail.from_address'),
                'from_name' => (string) config('campaign_mail.from_name'),
                'reply_to' => (string) config('campaign_mail.reply_to'),
                'created_by' => $user->id,
            ]);
            $campaign->save();

            $batch = [];
            $count = 0;
            $now = now('UTC');
            foreach ($eligibleQuery->cursor() as $person) {
                $email = CampaignAudience::normalizedEmail((string) ($person->normalized_email ?? ''));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }

                $batch[] = [
                    'email_campaign_id' => (int) $campaign->id,
                    'source_key' => (string) $person->source_key,
                    'email' => $email,
                    'normalized_email' => $email,
                    'contact_name' => mb_substr(trim((string) ($person->contact_name ?? '')), 0, 180),
                    'company_name' => mb_substr((string) ($person->company_name ?? ''), 0, 255),
                    'job_title' => mb_substr((string) ($person->job_title ?? ''), 0, 180),
                    'status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $count++;
                if (count($batch) === 500) {
                    DB::table('email_campaign_recipients')->insert($batch);
                    $batch = [];
                }
            }

            if ($count === 0) {
                throw ValidationException::withMessages([
                    'recipients' => 'Não há e-mails válidos elegíveis para esses filtros.',
                ]);
            }
            if ($batch !== []) {
                DB::table('email_campaign_recipients')->insert($batch);
            }

            return $campaign;
        });
    }

    public function start(User $user, EmailCampaign $campaign, bool $lawfulBasisConfirmed): void
    {
        abort_unless($user->isCommercialManager(), 403);
        DB::transaction(static function () use ($user, $campaign, $lawfulBasisConfirmed): void {
            $gate = DB::table('email_campaign_dispatch_gates')
                ->where('id', 1)
                ->lockForUpdate()
                ->first();
            if ($gate === null) {
                throw new LogicException('Campaign dispatch quota gate is missing.');
            }

            $locked = EmailCampaign::query()
                ->whereKey($campaign->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lawfulBasisConfirmed) {
                throw ValidationException::withMessages(['lawfulBasisConfirmed' => 'Confirme a base legal e a política de descadastro antes de iniciar.']);
            }
            if (! config('campaign_mail.enabled') || ! config('campaign_mail.live_enabled')) {
                throw ValidationException::withMessages(['campaign' => 'Envios reais estão desabilitados. Configure CAMPAIGN_MAIL_ENABLED=true e CAMPAIGN_MAIL_LIVE_ENABLED=true após os testes.']);
            }

            // EC_CAMPAIGNS_V7_PUBLIC_URL: usa domínio externo configurado sem trocar APP_URL local.
            $appUrl = app(CampaignUnsubscribeLink::class)->base() ?? '';
            $host = parse_url($appUrl, PHP_URL_HOST);
            if (parse_url($appUrl, PHP_URL_SCHEME) !== 'https'
                || ! is_string($host)
                || in_array(mb_strtolower($host), ['localhost', '127.0.0.1', '0.0.0.0'], true)) {
                throw ValidationException::withMessages(['campaign' => 'Configure APP_URL com HTTPS público para garantir o funcionamento do descadastro.']);
            }
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['campaign' => 'Somente rascunhos podem iniciar novos disparos.']);
            }
            if (! $locked->recipients()->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['campaign' => 'Não há destinatários habilitados.']);
            }

            // Imported rows must retain their reviewed local identity and address.
            app(CampaignImportedRecipientGuard::class)->assertReviewed($locked);
            DualCampaignSenders::prepare($locked);

            $locked->forceFill([
                'status' => 'running',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'started_at' => now(),
            ])->save();
        });
    }

    public function pause(User $user, EmailCampaign $campaign): void
    {
        abort_unless($user->isCommercialManager(), 403);

        DB::transaction(static function () use ($campaign): void {
            $locked = EmailCampaign::query()->whereKey($campaign->getKey())
                ->lockForUpdate()->first();
            if ($locked === null) {
                throw ValidationException::withMessages(['campaign' => 'A campanha não está mais disponível. Atualize a página.']);
            }
            if ($locked->status === 'paused') {
                return;
            }
            if ($locked->status !== 'running') {
                throw ValidationException::withMessages(['campaign' => 'Somente campanhas em envio podem ser pausadas. Atualize o status e tente novamente.']);
            }

            $locked->update(['status' => 'paused']);

            // Libera apenas tentativas NÃO iniciadas. UUID antigo deixa de
            // valer, então um job atrasado não pode enviar após retomar.
            EmailCampaignRecipient::query()
                ->where('email_campaign_id', $locked->id)
                ->where('status', 'reserved')
                ->update([
                    'status' => 'pending',
                    'reserved_at' => null,
                    'reservation_token' => null,
                ]);
        });
    }

    public function resume(User $user, EmailCampaign $campaign): void
    {
        abort_unless($user->isCommercialManager(), 403);

        DB::transaction(static function () use ($campaign): void {
            $locked = EmailCampaign::query()->whereKey($campaign->getKey())
                ->lockForUpdate()->first();
            if ($locked === null) {
                throw ValidationException::withMessages(['campaign' => 'A campanha não está mais disponível. Atualize a página.']);
            }
            if ($locked->status === 'running') {
                return;
            }
            if ($locked->status !== 'paused') {
                throw ValidationException::withMessages(['campaign' => 'Somente campanhas pausadas podem ser retomadas. Atualize o status e tente novamente.']);
            }
            if (! config('campaign_mail.enabled') || ! config('campaign_mail.live_enabled')) {
                throw ValidationException::withMessages(['campaign' => 'Envios reais estão desabilitados.']);
            }

            DualCampaignSenders::checkResume($locked);
            $locked->update(['status' => 'running']);
        });
    }

    public function cancel(User $user, EmailCampaign $campaign): void
    {
        abort_unless($user->isCommercialManager(), 403);

        DB::transaction(static function () use ($campaign): void {
            $locked = EmailCampaign::query()->whereKey($campaign->getKey())
                ->lockForUpdate()->first();
            if ($locked === null) {
                throw ValidationException::withMessages(['campaign' => 'A campanha não está mais disponível. Atualize a página.']);
            }
            if ($locked->status === 'canceled') {
                return;
            }
            if (! in_array($locked->status, ['draft', 'running', 'paused'], true)) {
                throw ValidationException::withMessages(['campaign' => 'Esta campanha não pode ser cancelada no estado atual. Atualize o status e tente novamente.']);
            }

            $locked->update(['status' => 'canceled']);
            EmailCampaignRecipient::query()
                ->where('email_campaign_id', $locked->id)
                ->whereIn('status', ['pending', 'reserved'])
                ->update([
                    'status' => 'canceled',
                    'reservation_token' => null,
                ]);
            // 'sending' é tentativa já iniciada: não sobrescrever nem
            // pressupor que o SMTP pode desfazer a mensagem.
        });
    }

    /** Envio de teste é sempre forçado ao endereço configurado, nunca aos contatos selecionados. */
    public function sendTest(User $user, string $subject, string $body): void
    {
        abort_unless($user->isCommercialManager(), 403);
        DualCampaignSenders::checkLegacyTest();
        if (! config('campaign_mail.enabled')) {
            throw ValidationException::withMessages(['campaign' => 'Habilite CAMPAIGN_MAIL_ENABLED=true para testar o SMTP.']);
        }
        $to = (string) config('campaign_mail.test_to');
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['campaign' => 'Configure CAMPAIGN_MAIL_TEST_TO com um e-mail autorizado.']);
        }
        $person = new EmailCampaignRecipient([
            'contact_name' => $user->name,
            'company_name' => 'ExportControl',
            'job_title' => '',
            'email' => $to,
        ]);
        $subject = app(CampaignContent::class)->render($subject, $person);
        $body = app(CampaignContent::class)->render($body, $person);
        Mail::mailer((string) config('campaign_mail.mailer', 'smtp'))
            ->to($to)
            ->send(new ProspectorCampaignMessage('[TESTE] '.$subject, $body, null, null, true));
    }

    public function suppress(string $email, string $reason = 'unsubscribe'): void
    {
        $normal = CampaignAudience::normalizedEmail($email);
        if (filter_var($normal, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        DB::transaction(static function () use ($normal, $reason): void {
            EmailCampaignSuppression::query()->firstOrCreate(
                ['normalized_email' => $normal], ['reason' => $reason],
            );
            EmailCampaignRecipient::query()
                ->where('normalized_email', $normal)
                ->whereIn('status', ['pending', 'reserved'])
                ->update(['status' => 'suppressed', 'reservation_token' => null]);
        });
    }
}
