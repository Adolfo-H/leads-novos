<?php

use App\Models\HubSpotCompany;
use App\Models\User;
use App\Services\Contacts\WhatsappCompanyQuickResearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/** @return array{actor:User, run:int, target:string, phones:list<string>} */
function waApprovalV3Fixture(): array
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();
    $company = HubSpotCompany::query()->create(['hubspot_id' => 'WA_APPROVAL_V3_COMPANY', 'name' => 'Agroterenas V3', 'domain' => 'agroterenas.example.org']);
    $name = 'Agroterenas V3';
    $run = (int) DB::table('whatsapp_company_web_runs_v87')->insertGetId([
        'target_key' => app(WhatsappCompanyQuickResearch::class)->keyFor($name), 'company_label' => $name,
        'status' => 'completed', 'findings_count' => 2, 'finished_at' => now(), 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $phones = ['551130395300', '5511971707811'];
    foreach ($phones as $phone) {
        DB::table('whatsapp_company_web_findings_v87')->insert([
            'run_id' => $run, 'phone_e164' => $phone, 'kind' => 'public_phone_not_verified',
            'provider' => 'tavily_index', 'source_url' => 'https://agroterenas.example.org/contato',
            'source_hash' => hash('sha256', $phone.'|https://agroterenas.example.org/contato'),
            'title' => 'Fonte de teste', 'discovered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return ['actor' => $actor, 'run' => $run, 'target' => 'hubspot:'.$company->id, 'phones' => $phones];
}

beforeEach(function (): void {
    Mail::fake();
    Queue::fake();
    Http::preventStrayRequests();
});

it('renders native checkboxes, selection controls and an approval POST without Livewire', function (): void {
    $f = waApprovalV3Fixture();
    $this->actingAs($f['actor'])->get(route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Agroterenas V3']))
        ->assertOk()->assertSee('name="wa89_phones[]"', false)->assertSee('form="wa89-approval-form"', false)
        ->assertSee('data-wa89-select-all', false)->assertSee('data-wa89-clear', false)
        ->assertSee('data-wa89-count', false)->assertSee('ec-whatsapp-selection-v3.js')
        ->assertSee('method="POST" action="'.e(route('contacts.whatsapp.public-approval-http-v3')).'"', false)
        ->assertDontSee('wire:click="selectAllPublicPhonesV89"', false);
    expect(DB::table('whatsapp_company_web_approved_v89')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('saves exactly the selected phone and redirects to the existing company search', function (): void {
    $f = waApprovalV3Fixture();
    $returnTo = route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Agroterenas V3']).'#wa12-company';
    $data = ['wa89_company' => 'Agroterenas V3', 'wa89_run_id' => $f['run'], 'wa89_target' => $f['target'], 'wa89_confirm' => '1', 'wa89_phones' => [$f['phones'][0]], 'wa89_note' => 'Conferido'];
    $this->actingAs($f['actor'])->post(route('contacts.whatsapp.public-approval-http-v3'), $data)->assertRedirect($returnTo)->assertSessionHasNoErrors()->assertSessionHas('wa89_saved');
    $this->assertDatabaseHas('whatsapp_company_web_approved_v89', ['phone_e164' => $f['phones'][0], 'note' => 'Conferido']);
    expect(DB::table('whatsapp_company_web_approved_v89')->count())->toBe(1)
        ->and(DB::table('whatsapp_phone_numbers')->where('e164', $f['phones'][0])->value('status'))->toBe('unknown');
    $this->post(route('contacts.whatsapp.public-approval-http-v3'), $data)->assertRedirect($returnTo);
    expect(DB::table('whatsapp_company_web_approved_v89')->count())->toBe(1);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('validates confirmation, destination and the actual findings and rejects sellers', function (): void {
    $f = waApprovalV3Fixture();
    $route = route('contacts.whatsapp.public-approval-http-v3');
    $data = ['wa89_company' => 'Agroterenas V3', 'wa89_run_id' => $f['run'], 'wa89_target' => $f['target'], 'wa89_confirm' => '1', 'wa89_phones' => $f['phones']];
    $this->actingAs($f['actor'])->post($route, array_replace($data, ['wa89_confirm' => '0']))->assertSessionHasErrors('wa89_confirm');
    $this->post($route, array_replace($data, ['wa89_target' => 'hubspot:999999']))->assertSessionHasErrors('wa89_target');
    $this->post($route, array_replace($data, ['wa89_phones' => ['5511999999999']]))->assertSessionHasErrors('wa89_selection');
    $this->post($route, array_replace($data, ['wa89_company' => 'Outra empresa']))->assertSessionHasErrors('wa89_selection');
    expect(DB::table('whatsapp_company_web_approved_v89')->count())->toBe(0);
    $seller = User::factory()->create(['email_verified_at' => now()]);
    $seller->forceFill(['commercial_role' => User::ROLE_SELLER])->save();
    $this->actingAs($seller)->post($route, $data)->assertForbidden();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});
