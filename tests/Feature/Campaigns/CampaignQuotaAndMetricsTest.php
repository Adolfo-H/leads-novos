<?php

use App\Jobs\SendEmailCampaignRecipient;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Services\Campaigns\CampaignContent;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Campaigns\CampaignPacing;
use App\Services\Campaigns\CampaignQueueHealth;
use App\Services\Campaigns\CampaignQueueMetrics;
use App\Services\Campaigns\CampaignQueueSimulator;
use App\Services\Campaigns\UnsubscribeToken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function auditQuotaCampaign(string $name): EmailCampaign
{
    return EmailCampaign::query()->create([
        'name' => $name,
        'subject' => 'Assunto fictício',
        'body' => 'Mensagem de teste sem conexão SMTP real.',
        'status' => 'running',
        'from_address' => 'sender@example.invalid',
        'from_name' => 'Teste',
        'reply_to' => 'sender@example.invalid',
    ]);
}

function auditQuotaRecipient(EmailCampaign $campaign, int $number, string $status = 'pending', array $attributes = []): EmailCampaignRecipient
{
    $email = 'audit'.$campaign->id.'-'.$number.'@example.invalid';

    return $campaign->recipients()->create(array_replace([
        'email' => $email,
        'normalized_email' => $email,
        'status' => $status,
    ], $attributes));
}

function auditQuotaJob(EmailCampaignRecipient $recipient): void
{
    (new SendEmailCampaignRecipient((int) $recipient->id, (string) $recipient->reservation_token))->handle(
        app(CampaignDispatcher::class), app(CampaignContent::class), app(UnsubscribeToken::class)
    );
}

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));
    config()->set('app.url', 'https://prospector.exportcontrol.com.br');
    config()->set('campaign_mail.unsubscribe_base_url', 'https://prospector.exportcontrol.com.br');
    config()->set('campaign_mail.enabled', true);
    config()->set('campaign_mail.live_enabled', true);
    config()->set('campaign_mail.mailer', 'array');
    config()->set('campaign_mail.per_hour', 100);
    config()->set('campaign_mail.per_day', 500);
    config()->set('campaign_mail.per_tick', 1);
    config()->set('campaign_mail.smtp_approved_per_hour', 100);
    config()->set('campaign_mail.smtp_approved_per_day', 500);
    config()->set('campaign_mail.smtp_approved_per_tick', 5);
});

it('does not renew the global legacy minute quota on repeated scheduler invocations', function (): void {
    $one = auditQuotaRecipient(auditQuotaCampaign('Primeira'), 1);
    $two = auditQuotaRecipient(auditQuotaCampaign('Segunda'), 2);

    expect(app(CampaignDispatcher::class)->tick())->toBe(1)
        ->and(app(CampaignDispatcher::class)->tick())->toBe(0)
        ->and($one->fresh()->status)->toBe('reserved')
        ->and($two->fresh()->status)->toBe('pending');
    $this->travel(61)->seconds();
    expect(app(CampaignDispatcher::class)->tick())->toBe(1)
        ->and($two->fresh()->status)->toBe('reserved');
    Queue::assertPushed(SendEmailCampaignRecipient::class, 2);
    Mail::assertNothingSent();
});

it('does not renew a campaign minute quota while other campaigns still have capacity', function (): void {
    config()->set('campaign_mail.per_tick', 5);
    $first = auditQuotaCampaign('Cadência individual');
    $one = auditQuotaRecipient($first, 1);
    $two = auditQuotaRecipient($first, 2);
    app(CampaignPacing::class)->save($first, 1);

    expect(app(CampaignDispatcher::class)->tick())->toBe(1);
    $other = auditQuotaRecipient(auditQuotaCampaign('Outra campanha'), 1);
    expect(app(CampaignDispatcher::class)->tick())->toBe(1)
        ->and($one->fresh()->status)->toBe('reserved')
        ->and($two->fresh()->status)->toBe('pending')
        ->and($other->fresh()->status)->toBe('reserved');
    Queue::assertPushed(SendEmailCampaignRecipient::class, 2);
    Mail::assertNothingSent();
});

it('rechecks the global minute quota for delayed legacy reservations before SMTP', function (): void {
    $one = auditQuotaRecipient(auditQuotaCampaign('Reserva anterior'), 1, 'reserved', [
        'reserved_at' => now('UTC')->subMinutes(3), 'reservation_token' => (string) Str::uuid(),
    ]);
    $two = auditQuotaRecipient(auditQuotaCampaign('Reserva atual'), 1, 'reserved', [
        'reserved_at' => now('UTC'), 'reservation_token' => (string) Str::uuid(),
    ]);
    auditQuotaJob($one);
    auditQuotaJob($two);

    expect($one->fresh()->status)->toBe('sent')
        ->and($two->fresh()->status)->toBe('pending')
        ->and($two->fresh()->attempts)->toBe(0)
        ->and($two->fresh()->reservation_token)->toBeNull()
        ->and($two->fresh()->attempted_at)->toBeNull();
    Mail::assertSentCount(1);
    Queue::assertNothingPushed();
});

it('rechecks individual pacing when delayed jobs arrive together', function (): void {
    config()->set('campaign_mail.per_tick', 5);
    $campaign = auditQuotaCampaign('Cadência manual');
    $one = auditQuotaRecipient($campaign, 1, 'reserved', [
        'reserved_at' => now('UTC')->subHours(2), 'reservation_token' => (string) Str::uuid(),
    ]);
    $two = auditQuotaRecipient($campaign, 2, 'reserved', [
        'reserved_at' => now('UTC'), 'reservation_token' => (string) Str::uuid(),
    ]);
    app(CampaignPacing::class)->save($campaign, 8);
    auditQuotaJob($one);
    auditQuotaJob($two);

    expect($one->fresh()->status)->toBe('sent')
        ->and($two->fresh()->status)->toBe('pending')
        ->and($two->fresh()->attempts)->toBe(0)
        ->and($two->fresh()->reservation_token)->toBeNull();
    Mail::assertSentCount(1);
    Queue::assertNothingPushed();
});

it('enforces an individual hourly quota even after the minute quota recovers', function (): void {
    config()->set('campaign_mail.per_tick', 5);
    $campaign = auditQuotaCampaign('Cadência individual por hora');
    auditQuotaRecipient($campaign, 1, 'sent', ['attempted_at' => now('UTC')->subMinutes(5), 'attempts' => 1]);
    $reserved = auditQuotaRecipient($campaign, 2, 'reserved', [
        'reserved_at' => now('UTC'), 'reservation_token' => (string) Str::uuid(),
    ]);
    app(CampaignPacing::class)->save($campaign, 8);
    auditQuotaJob($reserved);
    expect($reserved->fresh()->status)->toBe('pending')
        ->and($reserved->fresh()->attempts)->toBe(0);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('counts all queue states in one query and shares configured timeouts between diagnostics', function (): void {
    config()->set('campaign_mail.enabled', false);
    config()->set('campaign_mail.reserved_stale_minutes', 60);
    config()->set('campaign_mail.sending_stale_minutes', 10);
    $campaign = auditQuotaCampaign('Indicadores');
    auditQuotaRecipient($campaign, 1, 'reserved', ['reserved_at' => now('UTC')->subMinutes(45)]);
    auditQuotaRecipient($campaign, 2, 'reserved');
    auditQuotaRecipient($campaign, 3, 'sending', ['attempted_at' => now('UTC')->subMinutes(11)]);
    auditQuotaRecipient($campaign, 4, 'sending', ['attempted_at' => now('UTC')->subMinutes(10)]);
    auditQuotaRecipient($campaign, 5, 'sent', ['attempted_at' => now('UTC')]);
    auditQuotaRecipient($campaign, 6, 'replied', ['attempted_at' => now('UTC')]);
    auditQuotaRecipient($campaign, 7, 'uncertain');
    auditQuotaRecipient($campaign, 8, 'pending');
    auditQuotaRecipient($campaign, 9, 'suppressed');
    auditQuotaRecipient($campaign, 10, 'canceled');

    DB::enableQueryLog();
    DB::flushQueryLog();
    $metrics = app(CampaignQueueMetrics::class)->snapshot();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toHaveCount(1)
        ->and($metrics['reserved'])->toBe(2)
        ->and($metrics['sending'])->toBe(2)
        ->and($metrics['stale_reserved'])->toBe(1)
        ->and($metrics['stale_sending'])->toBe(1)
        ->and($metrics['attempted'])->toBe(4)
        ->and($metrics['sent'])->toBe(1)
        ->and($metrics['replied'])->toBe(1)
        ->and($metrics['uncertain'])->toBe(1)
        ->and($metrics['pending'])->toBe(1)
        ->and($metrics['suppressed'])->toBe(1)
        ->and($metrics['canceled'])->toBe(1);
    $health = app(CampaignQueueHealth::class)->snapshot();
    $report = app(CampaignQueueSimulator::class)->report(1);
    expect($health['safe_mode'])->toBeTrue()
        ->and($report['safe_mode'])->toBeTrue()
        ->and($health['stale_reserved'])->toBe($report['actual']['stale_reserved'])
        ->and($health['stale_sending'])->toBe($report['actual']['stale_sending']);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('reports zero for every queue counter when there are no recipients', function (): void {
    $metrics = app(CampaignQueueMetrics::class)->snapshot();
    foreach (['pending', 'reserved', 'sending', 'sent', 'uncertain', 'suppressed', 'replied', 'canceled', 'attempted', 'stale_reserved', 'stale_sending'] as $key) {
        expect($metrics[$key])->toBe(0);
    }
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});
