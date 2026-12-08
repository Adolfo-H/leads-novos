<?php

namespace App\Console\Commands;

use App\Console\Concerns\ReadsStringCommandInput;
use App\Models\EmailCampaignBounce;
use App\Models\EmailCampaignInboxCursor;
use App\Services\Campaigns\CampaignInbox;
use App\Services\Campaigns\DualCampaignSenders;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class SyncEmailCampaignReplies extends Command
{
    use ReadsStringCommandInput;

    // EC77_RECOVERY_OPTIONS: recuperação manual de cabeçalhos recentes, sem envio.
    protected $signature = 'campaigns:sync-replies {--backfill-days=0 : Recuperar respostas recentes (1 a 14 dias)} {--backfill-max=150 : Máximo de cabeçalhos recentes (10 a 300)} {--profile= : Caixa dedicada (publicidade ou propaganda)}';

    protected $description = 'Importa cabeçalhos de respostas IMAP relacionadas a envios do Prospector';

    public function handle(CampaignInbox $inbox): int
    {
        if (! config('campaign_mail.imap_enabled')) {
            $this->line('IMAP desabilitado. Habilite CAMPAIGN_IMAP_ENABLED após os testes.');

            return self::SUCCESS;
        }

        $profileKey = trim($this->stringOption('profile'));
        if ($profileKey !== '') {
            return $this->syncMailbox($inbox, $profileKey);
        }

        $result = $this->syncMailbox($inbox, '');
        if ((int) $this->option('backfill-days') === 0 && DualCampaignSenders::state()['enabled']) {
            foreach (DualCampaignSenders::KEYS as $key) {
                if ($this->syncMailbox($inbox, $key) !== self::SUCCESS) {
                    $result = self::FAILURE;
                }
            }
        }

        return $result;
    }

    private function syncMailbox(CampaignInbox $inbox, string $profileKey): int
    {
        $profile = $profileKey === '' ? null : DualCampaignSenders::profile($profileKey);
        if ($profileKey !== '' && $profile === null) {
            $this->error('Caixa dedicada inválida ou incompleta.');

            return self::FAILURE;
        }
        $mailbox = $profile['imap_username'] ?? (string) config('campaign_mail.imap_username');
        $password = $profile['imap_password'] ?? (string) config('campaign_mail.imap_password');
        if ($mailbox === '' || $password === '') {
            $this->error('Credenciais IMAP ausentes. Verifique o .env local (não compartilhe senhas).');

            return self::FAILURE;
        }
        $backfillDays = (int) $this->option('backfill-days');
        $backfillMax = (int) $this->option('backfill-max');
        if ($backfillDays < 0 || $backfillDays > 14 || $backfillMax < 10 || $backfillMax > 300) {
            $this->error('Informe 0–14 dias e 10–300 cabeçalhos.');

            return self::FAILURE;
        }
        $cursor = EmailCampaignInboxCursor::query()->where('mailbox', $mailbox)->first();
        $input = [
            'host' => $profile['imap_host'] ?? (string) config('campaign_mail.imap_host'),
            'port' => $profile['imap_port'] ?? (int) config('campaign_mail.imap_port', 993),
            'username' => $mailbox,
            'password' => $password,
            'folder' => $profileKey !== '' ? 'INBOX' : (string) config('campaign_mail.imap_folder', 'INBOX'),
            'since_uid' => (int) ($cursor->last_uid ?? 0),
            'known_validity' => (string) ($cursor->uid_validity ?? ''),
            'limit' => $backfillDays > 0 ? $backfillMax : 60,
            'backfill_days' => $backfillDays,
        ];
        $command = [(string) config('campaign_mail.python', 'python3'), base_path('tools/email/imap_fetch.py')];
        $process = new Process($command, base_path());
        $process->setTimeout($backfillDays > 0 ? 240 : 90);
        try {
            $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
            $process->run();
            if (! $process->isSuccessful()) {
                $this->error('O leitor IMAP falhou (sem expor credenciais). Verifique se python3 existe no container Sail e se o IMAP está acessível.');

                return self::FAILURE;
            }
            /** @var mixed $batch */
            $batch = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($batch) || ! isset($batch['uidvalidity'], $batch['last_uid'], $batch['initialized'], $batch['messages']) || ! is_array($batch['messages'])
                || (isset($batch['message_errors']) && ! is_array($batch['message_errors']))
                || (isset($batch['has_more']) && ! is_bool($batch['has_more']))
                || (isset($batch['backfill']) && ! is_bool($batch['backfill']))) {
                $this->error('Formato de resposta IMAP inválido.');

                return self::FAILURE;
            }
            /** @var array{uidvalidity:string,last_uid:int,initialized:bool,messages:list<array<string,mixed>>,message_errors?:list<array{uid:int,error_type:string}>,has_more?:bool,backfill?:bool} $batch */
            $previousBounces = EmailCampaignBounce::query()->where('mailbox', $mailbox)->count();
            $previousUnlinked = DB::table('email_campaign_unmatched_bounces')->where('mailbox', $mailbox)->count();
            $count = $inbox->import($mailbox, $batch);
            $newUnlinked = max(0, DB::table('email_campaign_unmatched_bounces')
                ->where('mailbox', $mailbox)->count() - $previousUnlinked);
            $this->info('Novos DSNs sem vínculo (para revisão): '.$newUnlinked);
            $newBounces = max(0, EmailCampaignBounce::query()->where('mailbox', $mailbox)->count() - $previousBounces);
            $this->info('Novas devoluções identificadas: '.$newBounces);
            $this->line('Cabeçalhos examinados: '.count($batch['messages']));
            if ($batch['has_more'] ?? false) {
                $this->warn('Ainda existem UIDs pendentes. A caixa nao sera considerada sincronizada ate concluir a leitura incremental.');
            }
            $messageErrors = $batch['message_errors'] ?? [];
            if ($messageErrors !== []) {
                $uids = implode(', ', array_map(
                    static fn (array $error): string => (string) $error['uid'].' ('.$error['error_type'].')',
                    $messageErrors,
                ));
                $this->warn('Cabeçalhos ignorados por erro de parsing — UID e tipo: '.$uids);
            }
            if ($batch['initialized']) {
                $this->line('Cursor IMAP inicializado. Mensagens antigas não foram lidas.');
            }
            $this->info('Novas respostas identificadas: '.$count);
            if ($backfillDays > 0 && $count === 0) {
                $this->warn('Nenhuma resposta vinculada. Confira a caixa IMAP, o Reply-To e os cabeçalhos In-Reply-To/References da mensagem.');
            }

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            if ($profileKey === '') {
                report($exception);
            }
            $this->error('Erro na sincronização IMAP: '.class_basename($exception).'.');

            return self::FAILURE;
        }
    }
}
