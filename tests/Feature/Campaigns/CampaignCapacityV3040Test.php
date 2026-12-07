<?php

use App\Models\EmailCampaign;
use App\Models\EmailCampaignSuppression;
use App\Models\User;
use App\Services\Campaigns\CampaignManager;
use App\Services\Campaigns\CampaignRecipientCapacityV3040;
use App\Services\Campaigns\CampaignSendPolicy;
use App\Services\Campaigns\CampaignTimingPreview;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'campaign_mail.enabled' => false,
        'campaign_mail.live_enabled' => false,
        'campaign_mail.max_recipients' => 1000,
        'campaign_mail.per_day' => 24000,
        'campaign_mail.per_hour' => 1000,
        'campaign_mail.per_tick' => 17,
        'campaign_mail.smtp_approved_per_day' => 24000,
        'campaign_mail.smtp_approved_per_hour' => 1000,
        'campaign_mail.smtp_approved_per_tick' => 17,
    ]);
});

function capacityV3040User(): User
{
    return User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
}

function capacityV3040Token(User $user, string $wizard): string
{
    $preview = json_decode(Crypt::decryptString((string) Cache::get('campaign-import-v27:'.$user->id.':'.$wizard)), true, 512, JSON_THROW_ON_ERROR);

    return (string) $preview['token'];
}

function capacityV3040State(): array
{
    return ['expected' => [], 'name' => 'Capacidade teste V3040', 'model' => 'initial', 'subject' => 'Teste', 'body' => 'Mensagem de teste sem envio externo.', 'hours' => '0'];
}

it('uses the active daily policy for selection without changing delivery rates', function (): void {
    $user = capacityV3040User();
    $policy = app(CampaignSendPolicy::class);
    expect(CampaignRecipientCapacityV3040::limit())->toBe(1000);
    $policy->saveLimits($user, 2000, 500, 8, true, true);
    expect(CampaignRecipientCapacityV3040::limit())->toBe(2000);
    $effective = $policy->effective();
    expect($effective['day'])->toBe(2000)->and($effective['hour'])->toBe(500)->and($effective['tick'])->toBe(8);
    config(['campaign_mail.smtp_approved_per_day' => 1500]);
    expect(CampaignRecipientCapacityV3040::limit())->toBe(1500);
    $policy->saveLimits($user, 1500, 500, 8, false, false);
    expect(CampaignRecipientCapacityV3040::limit())->toBe(1000);
});

it('automatically maps and selects 1010 eligible rows and saves a draft above the old ceiling', function (): void {
    $user = capacityV3040User();
    app(CampaignSendPolicy::class)->saveLimits($user, 2000, 500, 8, true, true);
    $wizard = (string) Str::uuid();
    $key = 'campaigns_wizard_v93_'.$wizard;
    $this->actingAs($user)->withSession([$key => capacityV3040State()]);
    $lines = ['full_name;email;current_company;current_company_position;email_type'];
    for ($i = 0; $i < 1011; $i++) {
        $lines[] = 'Contato '.$i.';cap'.$i.'@example.test;Empresa Exemplo;Cargo;business';
    }
    EmailCampaignSuppression::query()->create(['normalized_email' => 'cap1010@example.test', 'reason' => 'unsubscribe']);
    $file = UploadedFile::fake()->createWithContent('cap.csv', implode("\n", $lines));
    $this->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Fixture autorizada', 'import_file' => $file])->assertRedirect();
    $this->get(route('campaigns.import-v27.show', ['wizard_id' => $wizard]))->assertOk()->assertSee('1.010 de 1.010 marcados no arquivo inteiro')->assertSee('2.000');
    $payload = ['wizard_id' => $wizard, 'preview_token' => capacityV3040Token($user, $wizard), 'action' => 'add_batch', 'page' => 1, 'selected' => range(0, 24), 'selection_capacity' => 2000, 'batch_reference' => 'Registro fictício de autorização da fixture', 'permission_confirmed' => '1'];
    $this->post(route('campaigns.import-v27.add'), $payload)->assertSessionHasNoErrors()->assertRedirect(route('campaigns.wizard-v93', ['wizard_id' => $wizard, 'passo' => 'mensagem']));
    expect(session($key)['expected'])->toHaveCount(1010);
    $expected = session($key)['expected'];
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(1010);
    $this->post(route('campaigns.wizard-v93.save'), ['wizard_id' => $wizard])->assertSessionHasNoErrors()->assertRedirect();
    $draft = EmailCampaign::query()->where('name', 'Capacidade teste V3040')->firstOrFail();
    expect($draft->status)->toBe('draft')->and($draft->recipients()->count())->toBe(1010);
    expect($draft->recipients()->where('normalized_email', 'cap1010@example.test')->exists())->toBeFalse();

    // Edit a large draft: only the explicitly removed address must be canceled.
    $keys = array_keys($expected);
    $removedKey = array_pop($keys);
    $removedEmail = $expected[$removedKey];
    app(CampaignManager::class)->saveDraft($user, [
        'name' => 'Capacidade teste V3040',
        'subject' => 'Teste',
        'body' => 'Mensagem de teste sem envio externo.',
    ], $keys, $draft);
    expect($draft->recipients()->count())->toBe(1010)
        ->and($draft->recipients()->where('status', 'pending')->count())->toBe(1009)
        ->and($draft->recipients()->where('status', 'canceled')->count())->toBe(1)
        ->and($draft->recipients()->where('normalized_email', $removedEmail)->value('status'))->toBe('canceled');
    expect($draft->recipients()->where('status', 'pending')->whereNotNull('excluded_from_sequences_at')->exists())->toBeFalse()
        ->and($draft->recipients()->where('normalized_email', $removedEmail)->whereNotNull('excluded_from_sequences_at')->exists())->toBeTrue();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('leaves the excess unmarked, preserves other sources and rechecks capacity before adding', function (): void {
    $user = capacityV3040User();
    $policy = app(CampaignSendPolicy::class);
    $policy->saveLimits($user, 3, 3, 1, true, true);
    $wizard = (string) Str::uuid();
    $key = 'campaigns_wizard_v93_'.$wizard;
    $this->actingAs($user)->withSession([$key => ['expected' => ['manual:99' => 'already@example.test']]]);
    $this->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Fixture autorizada', 'paste' => 'a@example.test b@example.test c@example.test d@example.test'])->assertRedirect();
    $this->get(route('campaigns.import-v27.show', ['wizard_id' => $wizard]))->assertOk()->assertSee('2 de 4 marcados no arquivo inteiro')->assertSee('2 elegível(is) excede(m)');
    $this->post(route('campaigns.import-v27.add'), ['wizard_id' => $wizard, 'preview_token' => capacityV3040Token($user, $wizard), 'action' => 'mark_all'])->assertSessionHasNoErrors();
    $preview = json_decode(Crypt::decryptString((string) Cache::get('campaign-import-v27:'.$user->id.':'.$wizard)), true, 512, JSON_THROW_ON_ERROR);
    expect(array_keys($preview['marks']))->toBe([0, 1]);
    expect($preview['table']['rows'])->toHaveCount(4);
    $policy->saveLimits($user, 2, 2, 1, true, true);
    $this->post(route('campaigns.import-v27.add'), ['wizard_id' => $wizard, 'preview_token' => capacityV3040Token($user, $wizard), 'action' => 'add_batch', 'selected' => [0, 1], 'selection_capacity' => 2, 'permission_confirmed' => '1', 'batch_reference' => 'Registro fictício da fixture'])->assertSessionHasErrors('selected');
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0)->and(session($key)['expected'])->toBe(['manual:99' => 'already@example.test']);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('estimates the complete selected audience without truncating at 1000', function (): void {
    $policy = ['hour' => 500, 'tick' => 8, 'day' => 2000];
    expect(CampaignTimingPreview::estimate(1010, 0, $policy)['minutes'])->toBe(127)
        ->and(CampaignTimingPreview::estimate(1000, 0, $policy)['minutes'])->toBe(125);
});

it('rejects an explicitly reviewed legacy selection after the daily capacity drops', function (): void {
    $user = capacityV3040User();
    $policy = app(CampaignSendPolicy::class);
    $policy->saveLimits($user, 3, 3, 1, true, true);
    $wizard = (string) Str::uuid();
    $key = 'campaigns_wizard_v93_'.$wizard;
    $this->actingAs($user)->withSession([$key => capacityV3040State()]);
    $this->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Fixture autorizada', 'paste' => 'a@example.test b@example.test c@example.test'])->assertRedirect();
    $this->post(route('campaigns.import-v27.add'), [
        'wizard_id' => $wizard,
        'preview_token' => capacityV3040Token($user, $wizard),
        'action' => 'review_page',
        'page' => 1,
        'selected' => [0, 1, 2],
        'evidence' => [0 => 'Autorização fictícia A', 1 => 'Autorização fictícia B', 2 => 'Autorização fictícia C'],
        'permission_confirmed' => '1',
    ])->assertSessionHasNoErrors();
    $policy->saveLimits($user, 2, 2, 1, true, true);
    $this->post(route('campaigns.import-v27.add'), [
        'wizard_id' => $wizard,
        'preview_token' => capacityV3040Token($user, $wizard),
        'action' => 'add_reviewed',
        'permission_confirmed' => '1',
    ])->assertSessionHasErrors('selected');
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0)
        ->and(session($key)['expected'])->toBe([]);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
