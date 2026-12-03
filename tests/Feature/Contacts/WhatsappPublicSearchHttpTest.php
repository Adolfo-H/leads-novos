<?php

use App\Jobs\ResearchWhatsappCompanyWebV87;
use App\Models\User;
use App\Services\Contacts\WhatsappCompanyQuickResearch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

function waSearchHttpActor(bool $manager = true): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $manager ? User::ROLE_MANAGER : User::ROLE_SELLER])->save();

    return $actor;
}

beforeEach(function (): void {
    config()->set('whatsapp_public_search.tavily_token', 'http-search-test-key');
    config()->set('whatsapp_public_search.brave_token', '');
    Bus::fake([ResearchWhatsappCompanyWebV87::class]);
    Mail::fake();
    Http::preventStrayRequests();
});

it('renders a native POST form that submits a company name even without Livewire transport', function (): void {
    $this->actingAs(waSearchHttpActor())->get(route('contacts.whatsapp', ['aba' => 'operation']))
        ->assertOk()
        ->assertSee('method="POST" action="'.e(route('contacts.whatsapp.public-search-http-v2')).'"', false)
        ->assertSee('name="wa88_name"', false)
        ->assertDontSee('wire:submit="searchPublicCompanyV88"', false);
    Bus::assertNotDispatched(ResearchWhatsappCompanyWebV87::class);
});

it('queues a public search and returns to the company tab with the actual run visible', function (): void {
    $this->actingAs(waSearchHttpActor());
    $batchCount = DB::table('whatsapp_web_scan_batches')->count();
    $target = route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Agroterenas']).'#wa12-company';
    $this->from(route('contacts.whatsapp', ['aba' => 'operation']))
        ->post(route('contacts.whatsapp.public-search-http-v2'), ['wa88_name' => 'Agroterenas'])
        ->assertRedirect($target)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('whatsapp_company_web_runs_v87', [
        'company_label' => 'Agroterenas',
        'target_key' => app(WhatsappCompanyQuickResearch::class)->keyFor('Agroterenas'),
        'status' => 'queued',
    ]);
    $this->get(route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Agroterenas']))
        ->assertOk()->assertSee('Pesquisa solicitada. Aguardando a fila iniciar a consulta.')
        ->assertSee('Atualizar resultados');
    expect(DB::table('whatsapp_web_scan_batches')->count())->toBe($batchCount);
    Bus::assertDispatched(ResearchWhatsappCompanyWebV87::class, 1);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('keeps the search after refresh and does not start a duplicate job', function (): void {
    $this->actingAs(waSearchHttpActor());
    $post = route('contacts.whatsapp.public-search-http-v2');
    $get = route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Agroterenas']);
    $this->post($post, ['wa88_name' => 'Agroterenas'])->assertRedirect();
    $this->post($post, ['wa88_name' => 'Agroterenas'])->assertRedirect();
    $this->get($get)->assertOk();
    DB::table('whatsapp_company_web_runs_v87')->where('company_label', 'Agroterenas')->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);
    $this->get($get)->assertOk()->assertSee('Nenhum telefone encontrado nas fontes consultadas.');
    expect(DB::table('whatsapp_company_web_runs_v87')->count())->toBe(1);
    Bus::assertDispatched(ResearchWhatsappCompanyWebV87::class, 1);
});

it('returns validation and provider errors to the company tab instead of the old operation tab', function (): void {
    $this->actingAs(waSearchHttpActor());
    $post = route('contacts.whatsapp.public-search-http-v2');
    $target = route('contacts.whatsapp', ['aba' => 'company']).'#wa12-company';
    $this->from(route('contacts.whatsapp', ['aba' => 'operation']))
        ->post($post, ['wa88_name' => 'ab'])->assertRedirect($target)->assertSessionHasErrors('wa88_name');
    config()->set('whatsapp_public_search.tavily_token', '');
    config()->set('whatsapp_public_search.brave_token', '');
    $this->post($post, ['wa88_name' => 'Empresa sem dominio nem provedor'])->assertRedirect($target)->assertSessionHasErrors('wa88_name');
    expect(DB::table('whatsapp_company_web_runs_v87')->count())->toBe(0);
    Bus::assertNotDispatched(ResearchWhatsappCompanyWebV87::class);
});

it('does not start public research on GET or authorize a non-manager to submit a job', function (): void {
    $post = route('contacts.whatsapp.public-search-http-v2');
    $this->post($post, ['wa88_name' => 'Agroterenas'])->assertRedirect(route('login'));
    $this->actingAs(waSearchHttpActor(false))->post($post, ['wa88_name' => 'Agroterenas'])->assertForbidden();
    $this->actingAs(waSearchHttpActor())->get(route('contacts.whatsapp', ['aba' => 'company', 'wa_empresa' => 'Empresa nao pesquisada']))->assertOk();
    expect(DB::table('whatsapp_company_web_runs_v87')->count())->toBe(0);
    Bus::assertNotDispatched(ResearchWhatsappCompanyWebV87::class);
});
