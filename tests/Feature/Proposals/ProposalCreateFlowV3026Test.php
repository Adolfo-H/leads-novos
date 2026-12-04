<?php

use App\Models\Company;
use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Support\Cnpj;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    Http::preventStrayRequests();
    config(['services.receita_local.base_url' => '']);
    Mail::fake();
    Queue::fake();
    Storage::fake('local');
});

function v3026Actor(string $role = User::ROLE_MANAGER): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $role])->save();

    return $actor;
}

function v3026Company(string $base = '112223330001'): Company
{
    $company = Company::factory()->create(['cnpj_root' => substr($base, 0, 8), 'corporate_name' => 'COOPERATIVA FISCAL V3026', 'source' => 'receita-local']);
    $cnpj = $base.Cnpj::calculateCheckDigits($base);
    $company->establishments()->create(['cnpj' => $cnpj, 'order_number' => substr($base, 8, 4), 'check_digits' => substr($cnpj, 12, 2), 'type' => 'matrix', 'fantasy_name' => 'Cooperativa V3026', 'municipality_name' => 'PALOTINA', 'state' => 'PR', 'registration_status' => 'ATIVA', 'source' => 'receita-local']);

    return $company;
}

it('busca o cadastro completo em vez das primeiras vinte empresas', function (): void {
    for ($i = 0; $i < 30; $i++) {
        HubSpotCompany::query()->create(['hubspot_id' => 'v3026-list-'.$i, 'name' => 'AAA Empresa '.$i]);
    }
    $target = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-target', 'name' => 'ZETA Cooperativa', 'raw_properties' => ['CNPJ' => '11.222.333/0001-81', 'Descrição' => 'Não deve aparecer']]);
    $this->actingAs(v3026Actor(User::ROLE_SELLER))->getJson(route('proposals.company-picker-v3026', ['q' => 'zeta']))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', (string) $target->id)->assertJsonMissingPath('items.0.raw_properties')->assertDontSee('Não deve aparecer');
    $this->getJson(route('proposals.company-picker-v3026', ['q' => 'AAA']))->assertOk()->assertJsonCount(25, 'items')->assertJsonPath('has_more', true);
    $this->getJson(route('proposals.company-picker-v3026', ['q' => '%_']))->assertOk()->assertJsonCount(0, 'items');
    expect(EcProposal::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('protege a busca e a consulta por id de visitantes e usuários sem acesso comercial', function (): void {
    $target = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-secret', 'name' => 'Cadastro privado']);
    $url = route('proposals.company-picker-v3026', ['id' => $target->id]);
    $search = route('proposals.company-picker-v3026', ['q' => 'Cadastro privado']);
    $this->getJson($url)->assertUnauthorized();
    $this->getJson($search)->assertUnauthorized();

    // A UserFactory cria gestores por padrão. Simula um perfil não autorizado
    // apenas no objeto autenticado, sem gravar um perfil inválido no banco.
    $visitor = User::factory()->create(['email_verified_at' => now()]);
    $visitor->forceFill(['commercial_role' => 'visitor']);
    expect($visitor->isCommercialManager())->toBeFalse()
        ->and($visitor->isCommercialSeller())->toBeFalse();
    $this->actingAs($visitor)->getJson($url)->assertForbidden();
    $this->getJson($search)->assertForbidden();

    $unverified = User::factory()->unverified()->create();
    $this->actingAs($unverified)->getJson($url)->assertForbidden();
    $this->getJson($search)->assertForbidden();

    foreach ([User::ROLE_MANAGER, User::ROLE_SELLER] as $role) {
        $this->actingAs(v3026Actor($role))->getJson($url)->assertOk()->assertJsonPath('id', (string) $target->id);
        $this->getJson($search)->assertOk()->assertJsonPath('items.0.id', (string) $target->id);
        $this->getJson(route('proposals.company-picker-v3026', ['id' => 99999999]))->assertNotFound();
    }
    Http::assertNothingSent();
});

it('preenche a identidade fiscal local confiável e só oferece negócios associados', function (): void {
    $local = v3026Company();
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-safe', 'name' => 'Nome abreviado', 'company_id' => $local->id, 'matched_cnpj_root' => $local->cnpj_root, 'matched_company_name' => $local->corporate_name, 'match_source' => 'manual_manager']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => 'v3026-deal', 'name' => 'Licenciamento de teste', 'stage_label' => 'Proposta apresentada']);
    $mirror->deals()->attach($deal->id, ['is_primary' => true]);
    HubSpotDeal::query()->create(['hubspot_id' => 'v3026-other', 'name' => 'Negócio não associado']);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['q' => 'COOPERATIVA FISCAL']))->assertOk()->assertJsonPath('items.0.id', (string) $mirror->id);
    $this->getJson(route('proposals.company-picker-v3026', ['id' => $mirror->id]))->assertOk()->assertJsonPath('client_name', 'COOPERATIVA FISCAL V3026')->assertJsonPath('client_cnpj', '11.222.333/0001-81')->assertJsonPath('company_id', (string) $local->id)->assertJsonPath('city', 'PALOTINA')->assertJsonPath('registration_status', 'ATIVA')->assertJsonCount(1, 'deals')->assertJsonPath('deals.0.id', (string) $deal->id)->assertJsonMissingPath('client_contact')->assertJsonMissingPath('client_email');
    expect(EcProposal::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('não herda o CNPJ fiscal de outra empresa por associação insegura', function (): void {
    $local = v3026Company();
    $id = DB::table('hubspot_companies')->insertGetId(['hubspot_id' => 'v3026-unsafe', 'name' => 'Nome sem identificação fiscal', 'company_id' => $local->id, 'matched_cnpj_root' => $local->cnpj_root, 'match_source' => 'hubspot_related_explicit_cnpj', 'raw_properties' => json_encode(['Descrição' => 'CNPJ 11.222.333/0001-81']), 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['id' => $id]))->assertOk()->assertJsonPath('client_name', 'Nome sem identificação fiscal')->assertJsonPath('client_cnpj', null)->assertJsonPath('company_id', null);
    Http::assertNothingSent();
});

it('consulta a Receita local por CNPJ explícito, sem cadastrar empresa nem mudar o HubSpot', function (): void {
    config(['services.receita_local.base_url' => 'http://receita-data:8000']);
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-receita', 'name' => 'Abreviação no CRM', 'raw_properties' => ['CNPJ' => '11.222.333/0001-81']]);
    Http::fake(['http://receita-data:8000/groups/11222333' => Http::response(['company' => ['corporate_name' => 'Razão social Receita'], 'establishments' => [['establishment' => ['cnpj' => '11222333000181', 'type' => 'matrix', 'municipality_name' => 'TOLEDO', 'state' => 'PR']]]])]);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['id' => $mirror->id]))->assertOk()->assertJsonPath('client_name', 'Razão social Receita')->assertJsonPath('client_cnpj', '11.222.333/0001-81')->assertJsonPath('company_id', null)->assertJsonPath('source', 'Receita Federal · base local');
    expect(Company::query()->count())->toBe(0)->and($mirror->refresh()->company_id)->toBeNull();
    Http::assertSentCount(1);
});

it('mantém o CNPJ explícito da filial e não substitui pela matriz da mesma raiz', function (): void {
    $local = v3026Company();
    $base = '112223330002';
    $cnpj = $base.Cnpj::calculateCheckDigits($base);
    $local->establishments()->create(['cnpj' => $cnpj, 'order_number' => '0002', 'check_digits' => substr($cnpj, 12, 2), 'type' => 'branch', 'municipality_name' => 'TOLEDO', 'state' => 'PR', 'source' => 'receita-local']);
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-branch', 'name' => 'Filial CRM', 'company_id' => $local->id, 'matched_cnpj_root' => $local->cnpj_root, 'match_source' => 'manual_manager', 'raw_properties' => ['CNPJ' => $cnpj]]);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['id' => $mirror->id]))->assertOk()->assertJsonPath('client_cnpj', Cnpj::format($cnpj))->assertJsonPath('city', 'TOLEDO');
    Http::assertNothingSent();
});

it('não escolhe uma identidade se os CNPJs explícitos divergirem', function (): void {
    $local = v3026Company();
    $other = '123456780001';
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-conflict', 'name' => 'Conflito fiscal', 'company_id' => $local->id, 'match_source' => 'manual_manager', 'raw_properties' => ['CNPJ' => $other.Cnpj::calculateCheckDigits($other)]]);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['id' => $mirror->id]))->assertOk()->assertJsonPath('client_name', 'Conflito fiscal')->assertJsonPath('client_cnpj', null)->assertJsonPath('company_id', null);
    Http::assertNothingSent();
});

it('mantém o fallback manual quando a base Receita estiver indisponível', function (): void {
    config(['services.receita_local.base_url' => 'http://receita-data:8000']);
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-unavailable', 'name' => 'Cadastro CRM', 'raw_properties' => ['CNPJ' => '11.222.333/0001-81']]);
    Http::fake(['http://receita-data:8000/*' => Http::response([], 503)]);
    $this->actingAs(v3026Actor())->getJson(route('proposals.company-picker-v3026', ['id' => $mirror->id]))->assertOk()->assertJsonPath('client_name', 'Cadastro CRM')->assertJsonPath('client_cnpj', '11.222.333/0001-81')->assertJsonPath('company_id', null);
});

it('renderiza criação e edição com busca única, grupos e dados existentes preservados', function (): void {
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => 'v3026-edit', 'name' => 'Nome CRM de edição']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => 'v3026-edit-deal', 'name' => 'Negócio de edição']);
    $mirror->deals()->attach($deal->id);
    $actor = v3026Actor();
    $this->actingAs($actor)->get(route('proposals.create'))->assertOk()->assertSee('data-ec-proposal-create-v3026', false)->assertSee('data-service-group="LICENCIAMENTO ACOMPANHAMENTO"', false)->assertSee('data-service-group="RETROATIVAS"', false)->assertSee('data-service-group="DFE"', false)->assertSee('data-service-group="NFSE"', false)->assertDontSee('ecp-company-find')->assertDontSee('Procurar empresa');
    $before = DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number');
    $this->post(route('proposals.store'), ['client_name' => 'Razão manual existente', 'client_contact' => 'Contato manual', 'client_email' => 'teste@example.com', 'hubspot_company_id' => $mirror->id, 'hubspot_deal_id' => $deal->id, 'service_codes' => ['LICENCIAMENTO'], 'price_date' => '2026-11-23', 'recurring_total' => 3265, 'license_status' => 'NAO_ATIVO', 'validity_days' => 30, 'payment_days' => 10])->assertRedirect();
    $draft = EcProposal::query()->firstOrFail();
    expect($draft->status)->toBe('draft')->and($draft->client_name)->toBe('Razão manual existente')->and($draft->monthly_final)->toBe('617.65')->and(DB::table('ec_proposal_numbering')->where('id', 1)->value('next_number'))->toBe($before)->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    $this->get(route('proposals.edit', $draft))->assertOk()->assertSee('Razão manual existente')->assertSee('Contato manual')->assertSee('teste@example.com')->assertSee('Nome CRM de edição')->assertSee('Último cálculo salvo');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
