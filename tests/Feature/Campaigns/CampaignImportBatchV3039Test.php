<?php

use App\Models\CustomerRegistryEntry;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignSuppression;
use App\Models\HubSpotCompany;
use App\Models\HubSpotContact;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Campaigns\CampaignImportEligibilityService;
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
    config(['campaign_mail.enabled' => false, 'campaign_mail.live_enabled' => false, 'campaign_mail.max_recipients' => 1000]);
});

function v3039User(): User
{
    return User::factory()->create(['commercial_role' => User::ROLE_MANAGER, 'email_verified_at' => now()]);
}

function v3039Preview(User $user, string $wizard): array
{
    return json_decode(Crypt::decryptString((string) Cache::get('campaign-import-v27:'.$user->id.':'.$wizard)), true, 512, JSON_THROW_ON_ERROR);
}

function v3039Action(User $user, string $wizard, string $action, array $extra = []): array
{
    return array_replace(['wizard_id' => $wizard, 'preview_token' => v3039Preview($user, $wizard)['token'], 'action' => $action, 'page' => 1], $extra);
}

function v3039History(User $user, string $email, string $status = 'sent', string $campaignStatus = 'completed'): void
{
    $campaign = EmailCampaign::query()->create(['name' => 'Histórico fictício', 'subject' => 'Teste', 'body' => 'Teste sem envio', 'from_address' => 'origem@example.test', 'from_name' => 'Teste', 'reply_to' => 'origem@example.test', 'created_by' => $user->id, 'status' => $campaignStatus]);
    $campaign->recipients()->create(['email' => $email, 'normalized_email' => $email, 'status' => $status, 'sent_at' => $status === 'sent' ? now()->subYear() : null]);
}

it('screens previous sends, opt-outs, active campaigns, customers, domains and commercial associations without inventing fiscal identity', function (): void {
    $user = v3039User();
    EmailCampaignSuppression::query()->create(['normalized_email' => 'optout@example.test', 'reason' => 'unsubscribe']);
    v3039History($user, 'sent@example.test');
    v3039History($user, 'busy@example.test', 'pending', 'running');
    v3039History($user, 'uncertain@example.test', 'uncertain');
    $company = HubSpotCompany::query()->create(['hubspot_id' => '30390001', 'name' => 'Cliente Árvore', 'domain' => 'cliente-arvore.example.test', 'lifecycle_stage' => 'customer']);
    $contact = HubSpotContact::query()->create(['hubspot_id' => '30390002', 'email' => 'associated@gmail.com']);
    $company->contacts()->attach($contact->id, ['is_primary' => true]);
    HubSpotContact::query()->create(['hubspot_id' => '30390003', 'email' => 'customer@example.test', 'lifecycle_stage' => 'customer']);
    $open = HubSpotContact::query()->create(['hubspot_id' => '30390004', 'email' => 'deal@example.test']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '30390005', 'name' => 'Negociação', 'is_closed' => false, 'is_closed_won' => false]);
    $deal->contacts()->attach($open->id);
    CustomerRegistryEntry::query()->create(['corporate_name' => 'Cliente Registro', 'source' => 'test', 'enabled' => true]);
    CustomerRegistryEntry::query()->create(['corporate_name' => 'Cliente via HubSpot', 'source' => 'test', 'enabled' => true]);
    HubSpotContact::query()->create(['hubspot_id' => '30390007', 'email' => 'registry-hubspot@example.test', 'company_name' => 'Cliente via HubSpot']);
    $addresses = ['OPTOUT@example.test', 'sent@example.test', 'busy@example.test', 'uncertain@example.test', 'associated@gmail.com', 'customer@example.test', 'deal@example.test', 'x@cliente-arvore.example.test', 'other@gmail.com', 'registry@example.test', 'registry-hubspot@example.test', 'new@gmail.com'];
    $rows = array_map(static fn (string $email): array => ['email' => $email, 'company' => match ($email) {
        'other@gmail.com' => 'Cliente Arvore', 'registry@example.test' => 'Cliente Registro', default => ''
    }], $addresses);
    $blocked = app(CampaignImportEligibilityService::class)->blocked($rows, $user->id);
    expect($blocked)->toHaveCount(11)
        ->and($blocked['optout@example.test'])->toBe('suppressed')
        ->and($blocked['sent@example.test'])->toBe('sent')
        ->and($blocked['uncertain@example.test'])->toBe('sent')
        ->and($blocked['busy@example.test'])->toBe('active')
        ->and($blocked['associated@gmail.com'])->toBe('client')
        ->and($blocked['customer@example.test'])->toBe('client')
        ->and($blocked['deal@example.test'])->toBe('deal')
        ->and($blocked['x@cliente-arvore.example.test'])->toBe('domain')
        ->and($blocked['other@gmail.com'])->toBe('company')
        ->and($blocked['registry@example.test'])->toBe('company')
        ->and($blocked['registry-hubspot@example.test'])->toBe('company')
        ->and(isset($blocked['new@gmail.com']))->toBeFalse();
    Http::assertNothingSent();
});

it('selects an entire authorized batch across pages and advances directly to the message without sending', function (): void {
    $user = v3039User();
    $wizard = (string) Str::uuid();
    $key = 'campaigns_wizard_v93_'.$wizard;
    $this->actingAs($user)->withSession([$key => ['expected' => [], 'name' => 'Lote teste', 'model' => 'initial', 'subject' => 'Teste', 'body' => 'Mensagem de teste sem envio.', 'hours' => '0']]);
    $emails = array_map(static fn (int $i): string => 'batch'.$i.'@example.test', range(0, 30));
    $this->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Lista de teste', 'paste' => implode("\n", $emails)])->assertRedirect();
    $this->get(route('campaigns.import-v27.show', ['wizard_id' => $wizard]))->assertOk()->assertSee('Adicionar e continuar')->assertDontSee('Referência de permissão')->assertDontSee('Guardar revisão desta página');
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'mark_all'))->assertSessionHasNoErrors()->assertRedirect();
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0);
    $base = v3039Action($user, $wizard, 'add_batch', ['selected' => range(0, 24), 'batch_reference' => 'Registro fictício aplicável aos 31 destinatários']);
    $this->post(route('campaigns.import-v27.add'), $base)->assertSessionHasErrors('permission_confirmed');
    $this->post(route('campaigns.import-v27.add'), array_replace($base, ['permission_confirmed' => '1', 'batch_reference' => '']))->assertSessionHasErrors('batch_reference');
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0);
    $this->post(route('campaigns.import-v27.add'), $base + ['permission_confirmed' => '1'])->assertSessionHasNoErrors()->assertRedirect(route('campaigns.wizard-v93', ['wizard_id' => $wizard, 'passo' => 'mensagem']));
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(31)
        ->and(array_values(session($key)['expected']))->toEqualCanonicalizing($emails);
    $proof = (string) DB::table('email_campaign_import_contacts')->value('permission_reference');
    expect($proof)->not->toContain('Registro fictício')->and(Crypt::decryptString($proof))->toStartWith('Autorização em lote: ');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('explicitly selects only remaining capacity and rejects overflowing or newly blocked recipients', function (): void {
    $user = v3039User();
    $wizard = (string) Str::uuid();
    config(['campaign_mail.max_recipients' => 2]);
    $this->actingAs($user)->withSession(['campaigns_wizard_v93_'.$wizard => ['expected' => []]]);
    $this->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Lista de teste', 'paste' => 'a@example.test b@example.test c@example.test'])->assertRedirect();
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'mark_all'))->assertSessionHasNoErrors();
    $extra = ['permission_confirmed' => '1', 'batch_reference' => 'Registro fictício do lote', 'selected' => [0, 1, 2]];
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'add_batch', $extra))->assertSessionHasErrors('selected');
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'mark_capacity'))->assertSessionHasNoErrors();
    expect(array_keys(v3039Preview($user, $wizard)['marks']))->toBe([0, 1]);
    EmailCampaignSuppression::query()->create(['normalized_email' => 'a@example.test', 'reason' => 'unsubscribe']);
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'add_batch', array_replace($extra, ['selected' => [0, 1]])))->assertSessionHasErrors('selected');
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('blocks a client identified by the uploaded company even for a new personal address', function (): void {
    $user = v3039User();
    $wizard = (string) Str::uuid();
    HubSpotCompany::query()->create(['hubspot_id' => '30390006', 'name' => 'Empresa Já Cliente', 'lifecycle_stage' => 'customer']);
    $file = UploadedFile::fake()->createWithContent('fixture.csv', "email;current_company\nprivate@gmail.com;Empresa Ja Cliente\nnew@example.test;Outra Empresa\n");
    $this->actingAs($user)->withSession(['campaigns_wizard_v93_'.$wizard => ['expected' => []]])->post(route('campaigns.import-v27.upload'), ['wizard_id' => $wizard, 'source_label' => 'Lista de teste', 'import_file' => $file])->assertRedirect();
    $this->get(route('campaigns.import-v27.show', ['wizard_id' => $wizard]))->assertOk()->assertSee('Possível empresa cliente');
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'mark_all'))->assertSessionHasNoErrors();
    expect(array_keys(v3039Preview($user, $wizard)['marks']))->toBe([1]);
    $this->post(route('campaigns.import-v27.add'), v3039Action($user, $wizard, 'add_batch', ['selected' => [0, 1], 'permission_confirmed' => '1', 'batch_reference' => 'Registro fictício do lote']))->assertSessionHasErrors('selected');
    expect(DB::table('email_campaign_import_contacts')->count())->toBe(0);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});
