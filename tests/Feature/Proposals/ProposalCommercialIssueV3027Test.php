<?php

use App\Models\EcProposal;
use App\Models\HubSpotCompany;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\ProposalCrmPlanV3027;
use App\Services\Proposals\ProposalCrmPublisherV3027;
use App\Services\Proposals\ProposalPricing;
use App\Services\Proposals\ProposalSetupV3027;
use Database\Seeders\EcProposalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// The repository's Pest.php applies RefreshDatabase globally. Commit only the isolated
// in-memory test transaction when testing the durable publication journal.
function v3027CommitTestJournal(): void
{
    if (! app()->environment('testing') || config('database.default') !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:' || DB::transactionLevel() !== 1) {
        throw new RuntimeException('Teste de publicação exige exatamente uma transação SQLite em memória.');
    }
    RefreshDatabaseState::$migrated = false;
    DB::commit();
}

beforeEach(function (): void {
    Http::preventStrayRequests();

    Storage::fake('local');
    Mail::fake();
    config(['proposal_crm_v3027.enabled' => true, 'proposal_crm_v3027.pipeline' => 'default', 'proposal_crm_v3027.stage' => 'appointmentscheduled', 'services.hubspot.base_url' => 'https://api.hubapi.com', 'services.hubspot.access_token' => 'only-fake-v3027', 'services.hubspot.portal_id' => '123']);
});

function v3027Actor(string $role = User::ROLE_MANAGER): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => $role])->save();

    return $user;
}

function v3027DraftValues(): array
{
    return ['client_name' => 'Cliente reativação', 'service_codes' => ['LICENCIAMENTO'], 'price_date' => '2026-11-23', 'recurring_total' => 3265, 'license_status' => 'NAO_ATIVO', 'validity_days' => 30, 'payment_days' => 10];
}

it('isenta somente a implantação e mantém valores oficiais, rascunhos, revisões e numeração', function (): void {
    $this->seed(EcProposalCatalogSeeder::class);
    $actor = v3027Actor();
    $base = v3027DraftValues();
    $waiver = ['license_setup_waived' => true, 'license_setup_reason' => 'Reativação do ambiente existente', 'crm_publish' => true];
    $normal = app(ProposalPricing::class)->quote($base);
    $quote = app(ProposalPricing::class)->quote($base + $waiver);
    expect($normal['monthly_final'])->toBe('617.65')->and($normal['one_time_final'])->toBe('2470.58')
        ->and($quote['monthly_final'])->toBe($normal['monthly_final'])->and($quote['one_time_final'])->toBe('0.00')
        ->and($quote['items']['LICENCIAMENTO']['implementation_state'])->toBe('waived')
        ->and($quote['items']['LICENCIAMENTO']['implementation_original'])->toBe($normal['items']['LICENCIAMENTO']['implementation']);
    $this->actingAs($actor)->post(route('proposals.store'), $base + $waiver)->assertRedirect();
    $draft = EcProposal::query()->firstOrFail();
    expect($draft->status)->toBe('draft')->and($draft->getAttribute('license_setup_waived'))->toBeTrue()->and($draft->getAttribute('crm_publish'))->toBeTrue()->and($draft->one_time_final)->toBe('0.00')->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    $this->get(route('proposals.edit', $draft))->assertOk()->assertSee('Isentar implantação (R$ 0,00)')->assertSee('Reativação do ambiente existente');
    $this->get(route('proposals.show', $draft))->assertOk()->assertSee('Implantação de Licenciamento: isenta');
    $this->put(route('proposals.update', $draft), $base + ['license_setup_waived' => '0', 'crm_publish' => '0'])->assertRedirect();
    expect($draft->refresh()->getAttribute('license_setup_waived'))->toBeFalse()->and($draft->getAttribute('license_setup_reason'))->toBeNull()->and($draft->one_time_final)->toBe('2470.58');
    $this->post(route('proposals.store'), $base + ['license_setup_waived' => '1'])->assertSessionHasErrors('license_setup_reason');
    $combined = array_replace($base, ['service_codes' => ['LICENCIAMENTO', 'RETROATIVAS'], 'retro_total' => 1600, 'license_status' => 'SERA_CONTRATADO_NESTE_PEDIDO']);
    $withRetro = app(ProposalPricing::class)->quote($combined + $waiver);
    expect($withRetro['items']['RETROATIVAS']['one_time'])->not->toBe('0.00')->and($withRetro['one_time_final'])->toBe($withRetro['items']['RETROATIVAS']['one_time']);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

function v3027Issued(User $actor, bool $waived = false): EcProposal
{
    $mirror = HubSpotCompany::query()->create(['hubspot_id' => '12345', 'name' => 'Cliente teste V3027']);
    $quote = ['monthly_final' => '617.65', 'one_time_final' => $waived ? '0.00' : '2470.58', 'items' => ['LICENCIAMENTO' => ['quantity' => 272, 'monthly' => '617.65', 'one_time' => '0.00', 'implementation' => $waived ? '0.00' : '2470.58']]];
    $p = EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'issued', 'client_name' => 'Cliente teste V3027', 'hubspot_company_id' => $mirror->id,
        'service_codes' => ['LICENCIAMENTO'], 'proposal_numbers' => ['LICENCIAMENTO' => 1060], 'issued_on' => '2026-12-04', 'price_date' => '2026-11-23',
        'monthly_final' => $quote['monthly_final'], 'one_time_final' => $quote['one_time_final'], 'price_snapshot' => $quote, 'created_by' => $actor->id,
        'license_setup_waived' => $waived, 'license_setup_reason' => $waived ? 'Reativação' : null, 'crm_publish' => true, 'validity_days' => 30, 'payment_days' => 10,
    ]);
    $pdf = '%PDF-1.4 documento simulado';
    Storage::disk('local')->put('proposals/v3027.pdf', $pdf);
    $p->documents()->create(['kind' => 'proposal_pdf', 'service' => 'LICENCIAMENTO', 'storage_path' => 'proposals/v3027.pdf', 'original_name' => 'EC_1060.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', $pdf), 'bytes' => strlen($pdf)]);

    return $p;
}

/** Stateful HTTP fixture; no access to the actual portal. */
function v3027FakePortal(bool $loseLineResponse = false, bool $existing = false): object
{
    $remote = (object) ['deal' => $existing ? ['id' => '9001', 'properties' => ['dealname' => 'Negócio existente', 'description' => '', 'pipeline' => 'default', 'dealstage' => 'appointmentscheduled', 'deal_currency_code' => 'BRL', 'hs_is_closed' => 'false']] : null, 'items' => [], 'dealPosts' => 0, 'linePosts' => 0, 'lose' => $loseLineResponse];
    $remote->stagePatches = 0;
    $remote->denyLines = false;
    config(['proposal_crm_v3027.sent_stage' => '']);
    Http::fake(function (Request $request) use ($remote) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $body = $request->data();
        if ($path === '/crm/v3/objects/deals/search') {
            return Http::response(['results' => $remote->deal ? [$remote->deal] : []]);
        }
        if ($path === '/crm/v3/pipelines/deals/default/stages/appointmentscheduled') {
            return Http::response(['id' => 'appointmentscheduled', 'metadata' => ['isClosed' => 'false']]);
        }
        if ($path === '/crm/v3/objects/companies/12345') {
            return Http::response(['id' => '12345']);
        }
        if ($path === '/crm/v3/objects/deals' && $request->method() === 'POST') {
            $remote->dealPosts++;
            expect($body['associations'][0]['to']['id'])->toBe('12345')->and($body['associations'][0]['types'][0]['associationTypeId'])->toBe(5);
            $remote->deal = ['id' => '9001', 'properties' => $body['properties'] + ['hs_is_closed' => 'false']];

            return Http::response($remote->deal, 201);
        }
        if ($path === '/crm/v3/pipelines/deals/default/stages') {
            return Http::response(['results' => [
                ['id' => 'appointmentscheduled', 'label' => 'Prospects', 'displayOrder' => 0, 'metadata' => ['isClosed' => 'false']],
                ['id' => 'stage-sent-v3029', 'label' => 'Proposta enviada', 'displayOrder' => 1, 'metadata' => ['isClosed' => 'false']],
                ['id' => 'stage-later-v3029', 'label' => 'Proposta apresentada', 'displayOrder' => 2, 'metadata' => ['isClosed' => 'false']],
            ]]);
        }
        if ($path === '/crm/v3/objects/deals/9001' && $request->method() === 'PATCH') {
            $remote->stagePatches++;
            expect($body['properties'])->toBe(['dealstage' => 'stage-sent-v3029']);
            $remote->deal['properties']['dealstage'] = $body['properties']['dealstage'];

            return Http::response($remote->deal);
        }
        if ($path === '/crm/v3/objects/deals/9001') {
            return Http::response($remote->deal);
        }
        if ($path === '/crm/v4/objects/deals/9001/associations/companies') {
            return Http::response(['results' => [['toObjectId' => 12345, 'associationTypes' => [['category' => 'HUBSPOT_DEFINED', 'typeId' => 5]]]]]);
        }
        if ($path === '/crm/v4/objects/deals/9001/associations/line_items') {
            return Http::response(['results' => array_values(array_map(fn ($item) => ['toObjectId' => (int) $item['id']], $remote->items))]);
        }
        if ($path === '/crm/v3/objects/line_items' && $request->method() === 'POST') {
            $remote->linePosts++;
            if ($remote->denyLines) {
                return Http::response(['category' => 'MISSING_SCOPES'], 403);
            }
            expect($body['associations'][0]['to']['id'])->toBe('9001')->and($body['associations'][0]['types'][0]['associationTypeId'])->toBe(20);
            $id = (string) (10000 + $remote->linePosts);
            $remote->items[$id] = ['id' => $id, 'properties' => $body['properties'] + ['amount' => $body['properties']['price']]];
            if ($remote->lose) {
                $remote->lose = false;

                return Http::response([], 504); // creation succeeded but response was lost
            }

            return Http::response($remote->items[$id], 201);
        }
        if (preg_match('#^/crm/v3/objects/line_items/(\d+)$#D', $path, $m)) {
            return Http::response($remote->items[$m[1]] ?? [], isset($remote->items[$m[1]]) ? 200 : 404);
        }
        throw new RuntimeException('Chamada não prevista no teste: '.$path);
    });

    return $remote;
}

it('publica mensalidade e implantação em negócio novo, confirma vínculo e não duplica em nova tentativa', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor);
    v3027CommitTestJournal();
    $remote = v3027FakePortal();
    $publisher = app(ProposalCrmPublisherV3027::class);
    expect($publisher->publish($actor, $proposal))->toBe('Negócio e itens de linha publicados no HubSpot.');
    expect($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(2);
    $items = array_values($remote->items);
    expect($items[0]['properties']['name'])->toBe('Mensalidade')->and($items[0]['properties']['price'])->toBe('617.65')->and($items[0]['properties']['recurringbillingfrequency'])->toBe('monthly')->and($items[1]['properties']['name'])->toBe('Implantação')->and($items[1]['properties']['price'])->toBe('2470.58')->and($items[1]['properties'])->not->toHaveKey('recurringbillingfrequency');
    expect($proposal->refresh()->hubspot_deal_id)->not->toBeNull()->and(DB::table(ProposalCrmPublisherV3027::PUBLICATIONS)->value('state'))->toBe('complete')->and($proposal->status)->toBe('issued');
    $publisher->publish($actor, $proposal);
    expect($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(2);
    Mail::assertNothingSent();
});

it('não repete criação após resposta incerta, recupera o item pelo SKU e respeita isenção', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor, true);
    v3027CommitTestJournal();
    $remote = v3027FakePortal(true);
    $publisher = app(ProposalCrmPublisherV3027::class);
    expect($publisher->publish($actor, $proposal))->toContain('pendente')->and($remote->linePosts)->toBe(1)->and($proposal->refresh()->status)->toBe('issued');
    expect(DB::table(ProposalCrmPublisherV3027::STEPS)->where('step', 'LICENCIAMENTO_monthly')->value('state'))->toBe('sending');
    expect($publisher->publish($actor, $proposal))->toBe('Negócio e itens de linha publicados no HubSpot.')->and($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(1);
    expect(array_values($remote->items)[0]['properties']['price'])->toBe('617.65');
});

it('preserva negócio existente com itens de outra origem e bloqueia vendedor e rascunho', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '9001', 'name' => 'Negócio existente']);
    $proposal->forceFill(['hubspot_deal_id' => $deal->id])->save();
    v3027CommitTestJournal();
    $remote = v3027FakePortal(false, true);
    $remote->items['555'] = ['id' => '555', 'properties' => ['hs_sku' => 'MANUAL', 'price' => '100.00']];
    $this->actingAs(v3027Actor(User::ROLE_SELLER))->post(route('proposals.crm-publish-v3027', $proposal), ['confirm_publish' => '1'])->assertForbidden();
    $publisher = app(ProposalCrmPublisherV3027::class);
    expect($publisher->publish($actor, $proposal))->toContain('outra origem')->and($remote->dealPosts)->toBe(0)->and($remote->linePosts)->toBe(0);
    $proposal->forceFill(['status' => 'draft'])->save();
    expect($publisher->publish($actor, $proposal))->toContain('não solicitada ou indisponível')->and($remote->linePosts)->toBe(0);
});

it('rejeita auditoria de PDF divergente e total de CRM incompatível com implantação isenta', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor, true);
    $quote = $proposal->price_snapshot;
    $record = ['pdfs' => ['LICENCIAMENTO' => 'simulado.pdf'], 'servicos' => ['LICENCIAMENTO' => ['valor_mensal_final' => '617.65', 'implantacao_final' => '0.00', 'implantacao_isenta' => true]]];
    ProposalSetupV3027::assertRendered($quote, $record, ['LICENCIAMENTO'], true);
    $record['servicos']['LICENCIAMENTO']['implantacao_final'] = '2470.58';
    expect(fn () => ProposalSetupV3027::assertRendered($quote, $record, ['LICENCIAMENTO'], true))->toThrow(RuntimeException::class);
    $quote['items']['LICENCIAMENTO']['implementation'] = '2470.58';
    $proposal->forceFill(['price_snapshot' => $quote]);
    expect(fn () => ProposalCrmPlanV3027::build($proposal))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('recupera itens recusados com 403 no mesmo negócio e sincroniza a etapa ao registrar envio', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor, true);
    v3027CommitTestJournal();
    $remote = v3027FakePortal();
    $remote->denyLines = true;
    $publisher = app(ProposalCrmPublisherV3027::class);
    expect($publisher->publish($actor, $proposal))->toContain('crm.objects.line_items.write');
    expect($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(1)->and($remote->items)->toBe([])->and($remote->stagePatches)->toBe(0);
    $pub = DB::table(ProposalCrmPublisherV3027::PUBLICATIONS)->where('proposal_id', $proposal->id)->first();
    expect($pub->deal_external_id)->toBe('9001')->and($pub->state)->toBe('pending');
    expect($proposal->refresh()->hubspot_deal_id)->not->toBeNull();
    expect(DB::table(ProposalCrmPublisherV3027::STEPS)->where('step', 'LICENCIAMENTO_monthly')->value('state'))->toBe('rejected');
    // Reproduz a pendência da V30.28: negócio remoto confirmado no diário, ainda sem vínculo na proposta.
    $proposal->forceFill(['hubspot_deal_id' => null])->save();
    DB::table('ec_proposal_events')->where('proposal_id', $proposal->id)->where('event', 'proposal_hubspot_link_v305')->delete();
    $this->actingAs($actor)->post(route('proposals.status', $proposal), ['status' => 'sent', 'evidence' => 'Proposta enviada ao cliente via e-mail.'])->assertRedirect(route('proposals.show', $proposal));
    expect($proposal->refresh()->status)->toBe('sent')->and($remote->deal['properties']['dealstage'])->toBe('stage-sent-v3029')->and($remote->stagePatches)->toBe(1);
    $remote->denyLines = false;
    $this->post(route('proposals.crm-publish-v3027', $proposal), ['confirm_publish' => '1'])->assertRedirect(route('proposals.show', $proposal));
    expect($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(2)->and($remote->stagePatches)->toBe(1)->and(count($remote->items))->toBe(1);
    $item = array_values($remote->items)[0]['properties'];
    expect($item['price'])->toBe('617.65')->and($item['recurringbillingfrequency'])->toBe('monthly');
    expect(DB::table(ProposalCrmPublisherV3027::PUBLICATIONS)->where('proposal_id', $proposal->id)->value('state'))->toBe('complete');
    expect(HubSpotDeal::query()->where('hubspot_id', '9001')->value('stage_label'))->toBe('Proposta enviada');
    expect(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('preserva etapa posterior e impede alteração quando a etapa enviada não existe', function (): void {
    $actor = v3027Actor();
    $proposal = v3027Issued($actor, true);
    v3027CommitTestJournal();
    $remote = v3027FakePortal();
    $publisher = app(ProposalCrmPublisherV3027::class);
    expect($publisher->publish($actor, $proposal))->toBe('Negócio e itens de linha publicados no HubSpot.');
    $proposal->refresh()->forceFill(['status' => 'sent'])->save();
    $remote->deal['properties']['dealstage'] = 'stage-later-v3029';
    expect($publisher->syncSent($actor, $proposal))->toContain('etapa posterior')->and($remote->stagePatches)->toBe(0);
    config(['proposal_crm_v3027.sent_stage' => 'stage-does-not-exist']);
    expect($publisher->syncSent($actor, $proposal))->toContain('pendente')->and($remote->stagePatches)->toBe(0);
    expect($remote->dealPosts)->toBe(1)->and($remote->linePosts)->toBe(1);
});
