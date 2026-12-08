<?php

use App\Models\EmailCampaign;
use App\Models\EmailCampaignInboxCursor;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailCampaignReply;
use App\Models\EmailCampaignTestMessage;
use App\Models\User;
use App\Services\Campaigns\CampaignAutomaticFollowups;
use App\Services\Campaigns\CampaignImapHealth;
use App\Services\Campaigns\CampaignInbox;
use App\Services\Campaigns\CampaignSequenceGuard;
use App\Services\Campaigns\CampaignSequencePlanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    config()->set('campaign_mail.enabled', false);
    config()->set('campaign_mail.live_enabled', false);
    config()->set('campaign_mail.auto_followups_enabled', false);
});

afterEach(function (): void {
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

function ecAudit03Manager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

function ecAudit03Campaign(?User $user = null, int $days = 10): EmailCampaign
{
    return EmailCampaign::query()->create([
        'name' => 'Auditoria de continuidade', 'subject' => 'Mensagem comercial original',
        'body' => 'Mensagem fictícia de homologação sem envio real.', 'status' => 'completed',
        'from_address' => 'box@example.test', 'from_name' => 'ExportControl',
        'reply_to' => 'box@example.test', 'created_by' => $user?->id,
        'completed_at' => now('UTC')->subDays($days),
    ]);
}

function ecAudit03Recipient(EmailCampaign $campaign, string $email, string $id, int $days = 10): EmailCampaignRecipient
{
    return $campaign->recipients()->create([
        'email' => $email, 'normalized_email' => $email, 'status' => 'sent',
        'message_id' => $id, 'attempted_at' => now('UTC')->subDays($days),
        'sent_at' => now('UTC')->subDays($days),
    ]);
}

function ecAudit03Message(string $direct, string $references = '', int $uid = 51): array
{
    return [
        'uid' => $uid, 'from_email' => 'client@example.test', 'subject' => 'Re: Mensagem comercial original',
        'in_reply_to' => $direct, 'references' => $references, 'auto_submitted' => 'no',
        'message_id' => '<incoming-'.$uid.'@example.test>', 'received_at' => now('UTC')->toIso8601String(),
    ];
}

function ecAudit03Batch(array $messages = [], int $last = 51): array
{
    return ['uidvalidity' => '12345', 'last_uid' => $last, 'initialized' => false, 'messages' => $messages];
}

function ecAudit03Imap(): void
{
    config()->set('campaign_mail.imap_enabled', true);
    config()->set('campaign_mail.imap_username', 'box@example.test');
    config()->set('campaign_mail.imap_host', 'imap.example.test');
    config()->set('campaign_mail.imap_password', 'ficticio');
    config()->set('campaign_mail.imap_stale_minutes', 15);
}

function ecAudit03Cursor(string $syncedAt): EmailCampaignInboxCursor
{
    $cursor = EmailCampaignInboxCursor::query()->create([
        'mailbox' => 'box@example.test', 'uid_validity' => '12345', 'last_uid' => 10,
    ]);
    // Store the explicit instant as CampaignInbox does, then read the DB value.
    DB::table('email_campaign_inbox_cursors')->where('id', $cursor->id)->update([
        'last_synced_at' => $syncedAt,
    ]);

    return $cursor->refresh();
}

it('prioritizes the direct parent over older commercial references', function (): void {
    $old = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'a-old@example.test');
    $new = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'z-new+round_2@example.test');
    $batch = ecAudit03Batch([ecAudit03Message('<'.$new->message_id.'>', '<'.$old->message_id.'> <'.$new->message_id.'>')]);
    $inbox = app(CampaignInbox::class);
    expect($inbox->import('box@example.test', $batch))->toBe(1)
        ->and(EmailCampaignReply::query()->firstOrFail()->email_campaign_recipient_id)->toBe($new->id)
        ->and($old->fresh()->replied_at)->toBeNull()
        ->and($new->fresh()->replied_at)->not->toBeNull()
        ->and($inbox->import('box@example.test', $batch))->toBe(0);
});

it('uses the most recent known reference when the direct parent is external', function (): void {
    $old = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'a-old@example.test');
    $new = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'z-new@example.test');
    $batch = ecAudit03Batch([ecAudit03Message('<external@example.test>', '<'.$old->message_id.'> <'.$new->message_id.'>')]);
    expect(app(CampaignInbox::class)->import('box@example.test', $batch))->toBe(1)
        ->and(EmailCampaignReply::query()->firstOrFail()->email_campaign_recipient_id)->toBe($new->id);
});

it('does not let an old tracked test hide a direct commercial reply', function (): void {
    $campaign = ecAudit03Campaign();
    $test = EmailCampaignTestMessage::query()->create([
        'email_campaign_id' => $campaign->id, 'test_to' => 'client@example.test',
        'message_id' => 'old-test@example.test', 'status' => 'smtp_accepted',
        'attempted_at' => now('UTC')->subDay(), 'sent_at' => now('UTC')->subDay(),
    ]);
    $recipient = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'direct@example.test');
    $batch = ecAudit03Batch([ecAudit03Message('<'.$recipient->message_id.'>', '<'.$test->message_id.'>')]);
    expect(app(CampaignInbox::class)->import('box@example.test', $batch))->toBe(1)
        ->and(EmailCampaignReply::query()->firstOrFail()->email_campaign_recipient_id)->toBe($recipient->id)
        ->and($test->fresh()->replied_at)->toBeNull();
});

it('never converts a replayed tracked test into a commercial reply', function (): void {
    $recipient = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'older-commercial@example.test');
    $test = EmailCampaignTestMessage::query()->create([
        'email_campaign_id' => $recipient->email_campaign_id, 'test_to' => 'client@example.test',
        'message_id' => 'direct-test@example.test', 'status' => 'smtp_accepted',
        'attempted_at' => now('UTC')->subDay(), 'sent_at' => now('UTC')->subDay(),
    ]);
    $batch = ecAudit03Batch([ecAudit03Message('<'.$test->message_id.'>', '<'.$recipient->message_id.'>')]);
    $inbox = app(CampaignInbox::class);
    expect($inbox->import('box@example.test', $batch))->toBe(1)
        ->and($inbox->import('box@example.test', $batch))->toBe(0)
        ->and(EmailCampaignReply::query()->count())->toBe(0)
        ->and($recipient->fresh()->replied_at)->toBeNull();
});

it('preserves the incremental cursor during historical recovery even with a higher UID', function (): void {
    ecAudit03Imap();
    $recipient = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'historical@example.test');
    $cursor = ecAudit03Cursor(now('UTC')->subHour()->toIso8601String());
    $before = $cursor->getRawOriginal('last_synced_at');
    expect(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('stale');
    expect(app(CampaignInbox::class)->import('box@example.test', ecAudit03Batch([ecAudit03Message('<'.$recipient->message_id.'>')]), true))->toBe(1)
        ->and($cursor->fresh()->last_uid)->toBe(10)
        ->and($cursor->fresh()->getRawOriginal('last_synced_at'))->toBe($before)
        ->and(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('stale');
    $mismatch = array_replace(ecAudit03Batch(), ['uidvalidity' => '23456']);
    expect(fn () => app(CampaignInbox::class)->import('box@example.test', $mismatch, true))->toThrow(RuntimeException::class);
    expect($cursor->fresh()->uid_validity)->toBe('12345');
});

it('does not mark a partial incremental batch healthy and does not let backfill refresh it', function (): void {
    ecAudit03Imap();
    $cursor = ecAudit03Cursor(now('UTC')->toIso8601String());
    expect(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('healthy');
    $inbox = app(CampaignInbox::class);
    $inbox->import('box@example.test', ecAudit03Batch([], 70) + ['has_more' => true]);
    expect($cursor->fresh()->last_uid)->toBe(70)
        ->and($cursor->fresh()->last_synced_at)->toBeNull()
        ->and(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('stale');
    $inbox->import('box@example.test', ecAudit03Batch([], 70) + ['backfill' => true]);
    expect($cursor->fresh()->last_synced_at)->toBeNull();
    $inbox->import('box@example.test', ecAudit03Batch([], 85) + ['has_more' => false]);
    expect($cursor->fresh()->last_uid)->toBe(85)
        ->and(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('healthy');
});

it('does not classify a MIME delivery report without structured failure as a human reply', function (): void {
    $recipient = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'delivery@example.test');
    $message = ecAudit03Message('<'.$recipient->message_id.'>') + ['delivery_report' => true];
    expect(app(CampaignInbox::class)->import('box@example.test', ecAudit03Batch([$message])))->toBe(0)
        ->and(EmailCampaignReply::query()->count())->toBe(0)
        ->and($recipient->fresh()->replied_at)->toBeNull();
});

it('revalidates global uncertain sends and known replies even after a followup draft was prepared', function (string $blockedBy): void {
    $manager = ecAudit03Manager();
    $source = ecAudit03Campaign($manager);
    ecAudit03Recipient($source, 'client@example.test', 'original@example.test');
    $planner = app(CampaignSequencePlanner::class);
    $id = $planner->create($manager, $source, 'Retomada', 1, 'Segundo contato', 'Mensagem fictícia de retorno.');
    $draftId = $planner->prepare($manager, $id);
    $candidate = EmailCampaignRecipient::query()->where('email_campaign_id', $draftId)->firstOrFail();
    $candidate->update(['status' => 'reserved', 'reservation_token' => (string) Str::uuid(), 'reserved_at' => now('UTC')]);
    $other = ecAudit03Recipient(ecAudit03Campaign(), 'client@example.test', 'other@example.test');
    $other->update($blockedBy === 'uncertain' ? ['status' => 'uncertain'] : ['replied_at' => now('UTC')]);
    expect(app(CampaignSequenceGuard::class)->suppressIfAnswered($candidate))->toBeTrue()
        ->and($candidate->fresh()->status)->toBe('suppressed')
        ->and($candidate->fresh()->reservation_token)->toBeNull();
})->with(['uncertain', 'reply']);

it('reaches a due automatic plan beyond the first fifteen future plans', function (): void {
    ecAudit03Imap();
    ecAudit03Cursor(now('UTC')->toIso8601String());
    config()->set('campaign_mail.enabled', true);
    config()->set('campaign_mail.live_enabled', true);
    config()->set('campaign_mail.auto_followups_enabled', true);
    config()->set('campaign_mail.unsubscribe_base_url', 'https://unsubscribe.example.com');
    $manager = ecAudit03Manager();
    $planner = app(CampaignSequencePlanner::class);
    $lastId = 0;
    for ($i = 0; $i < 16; $i++) {
        $days = $i === 15 ? 10 : 0;
        $root = ecAudit03Campaign($manager, $days);
        ecAudit03Recipient($root, 'client'.$i.'@example.test', 'automatic-'.$i.'@example.test', $days);
        $lastId = $planner->create($manager, $root, 'Retomada', 3, 'Segundo contato', 'Mensagem fictícia de retorno.', true, 1);
        DB::table('email_campaign_sequences')->where('id', $lastId)->update(['send_time_local' => null]);
    }
    expect(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('healthy')
        ->and(app(CampaignAutomaticFollowups::class)->isReady())->toBeTrue();
    expect(app(CampaignAutomaticFollowups::class)->tick())->toBe(1)
        ->and(DB::table('email_campaign_sequences')->where('id', $lastId)->value('status'))->toBe('finished')
        ->and(EmailCampaign::query()->where('status', 'running')->count())->toBe(1);
});

it('reaches a due manual draft beyond the first twenty future plans', function (): void {
    config()->set('campaign_mail.followup_drafts_enabled', true);
    $manager = ecAudit03Manager();
    $planner = app(CampaignSequencePlanner::class);
    $lastId = 0;
    for ($i = 0; $i < 21; $i++) {
        $days = $i === 20 ? 10 : 0;
        $root = ecAudit03Campaign($manager, $days);
        ecAudit03Recipient($root, 'draft'.$i.'@example.test', 'draft-'.$i.'@example.test', $days);
        $lastId = $planner->create($manager, $root, 'Retomada', 3, 'Segundo contato', 'Mensagem fictícia de retorno.');
    }
    $this->artisan('campaigns:prepare-followup-drafts')->assertExitCode(0);
    expect(DB::table('email_campaign_sequences')->where('id', $lastId)->value('status'))->toBe('prepared')
        ->and(EmailCampaign::query()->where('status', 'draft')->count())->toBe(1);
});

it('persists timezone-aware legacy health and rejects future synchronization timestamps', function (): void {
    ecAudit03Imap();
    app(CampaignInbox::class)->import('box@example.test', ecAudit03Batch());
    $query = DB::table('email_campaign_inbox_cursors')->where('mailbox', 'box@example.test');
    expect((string) $query->value('last_synced_at'))->toMatch('/(?:Z|[+-]\d{2}(?::?\d{2})?)$/iD')
        ->and(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('healthy');
    $query->update(['last_synced_at' => now('UTC')->addHour()->toIso8601String()]);
    expect(app(CampaignImapHealth::class)->snapshot()['state'])->toBe('stale');
});
