<?php

use App\Models\EcProposal;
use App\Models\HubSpotDeal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalAttachmentAcceptanceV29;
use App\Services\Proposals\ProposalCommercialStatusV30;
use App\Services\Proposals\ProposalListActionsV308;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function v308Actor(string $role = User::ROLE_MANAGER): User
{
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => $role])->save();

    return $actor;
}

function v308Proposal(array $attrs = []): EcProposal
{
    return EcProposal::query()->create(array_replace([
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'sent',
        'client_name' => 'Empresa V308', 'service_codes' => ['ACOMPANHAMENTO'],
        'proposal_numbers' => ['ACOMPANHAMENTO' => 1059], 'issued_on' => '2026-11-30',
        'monthly_final' => '636.00',
    ], $attrs));
}

function v308Event(EcProposal $p, string $event, array $metadata): void
{
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => $event, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'actor_id' => null, 'created_at' => now()]);
}

it('retira toda a família da lista e restaura sem alterar documentos ou situação', function (): void {
    Storage::fake('local');
    $actor = v308Actor();
    $p = v308Proposal();
    $revision = v308Proposal(['origin' => 'revision', 'parent_id' => $p->id, 'revision' => 1, 'status' => 'accepted']);
    $other = v308Proposal(['client_name' => 'Outra proposta independente']);
    $file = 'proposals/test-v308.pdf';
    Storage::disk('local')->put($file, '%PDF-1.4 test');
    $p->documents()->create(['kind' => 'proposal_pdf', 'service' => 'ACOMPANHAMENTO', 'original_name' => 'test-v308.pdf', 'storage_path' => $file, 'mime' => 'application/pdf', 'sha256' => hash('sha256', '%PDF-1.4 test'), 'bytes' => 13]);
    DB::table('ec_proposal_number_ledger')->insert(['number' => 1059, 'proposal_id' => $p->id, 'service' => 'ACOMPANHAMENTO', 'source' => 'issued', 'created_at' => now(), 'updated_at' => now()]);
    $reader = app(HistoricalProposalReadModel::class);
    $this->actingAs($actor)->post(route('proposals.list-archive-v308', $revision), ['operation' => 'archive', 'return_status' => 'accepted'])->assertRedirect();
    expect(ProposalListActionsV308::archived($p))->toBeTrue()->and(ProposalListActionsV308::archived($revision))->toBeTrue();
    $active = $reader->listing(Request::create('/propostas'));
    expect($active['counts']['total'])->toBe(1)->and($active['counts']['accepted'])->toBe(0)->and($active['counts']['archived'])->toBe(1)->and($active['page']->items()[0]->id)->toBe($other->id);
    $archived = $reader->listing(Request::create('/propostas', 'GET', ['hist_status' => 'archived']));
    expect($archived['page']->total())->toBe(1)->and($archived['page']->items()[0]->id)->toBe($revision->id);
    $this->get(route('proposals.index', ['hist_status' => 'archived']))->assertOk()->assertSee('Propostas arquivadas')->assertSee('Confirmar restauração');
    $this->post(route('proposals.list-archive-v308', $p), ['operation' => 'archive'])->assertRedirect();
    expect(DB::table('ec_proposal_events')->where('event', ProposalListActionsV308::ARCHIVE)->count())->toBe(1);
    $this->post(route('proposals.list-archive-v308', $p), ['operation' => 'restore', 'return_status' => 'archived'])->assertRedirect();
    expect($reader->listing(Request::create('/propostas'))['counts']['accepted'])->toBe(1)
        ->and($p->refresh()->status)->toBe('sent')->and($revision->refresh()->status)->toBe('accepted')
        ->and($revision->proposal_numbers)->toBe($p->proposal_numbers)->and(DB::table('ec_proposal_number_ledger')->count())->toBe(1)
        ->and(EcProposal::query()->count())->toBe(3);
    Storage::disk('local')->assertExists($file);
    expect($p->documents()->count())->toBe(1);
});

it('protege a ação de arquivamento contra vendedor, visitante e geração em andamento', function (): void {
    $p = v308Proposal();
    $route = route('proposals.list-archive-v308', $p);
    $this->post($route, ['operation' => 'archive'])->assertRedirect();
    $this->actingAs(v308Actor(User::ROLE_SELLER))->post($route, ['operation' => 'archive'])->assertForbidden();
    $p->forceFill(['status' => 'generating'])->save();
    $this->actingAs(v308Actor())->post($route, ['operation' => 'archive'])->assertSessionHasErrors('proposal');
    expect(DB::table('ec_proposal_events')->where('event', ProposalListActionsV308::ARCHIVE)->count())->toBe(0);
});

it('abre o negócio externo comprovado mesmo quando o espelho não tem o registro', function (): void {
    Storage::fake('local');
    config(['services.hubspot.portal_id' => '21358298']);
    $p = v308Proposal(['origin' => 'imported', 'status' => 'imported']);
    v308Event($p, ProposalCommercialStatusV30::PREFIX.'discarded', ['state' => 'discarded', 'attachments' => [['deal_id' => '123456789', 'deal_name' => 'Negócio comprovado']]]);
    $links = ProposalListActionsV308::dealLinks([$p]);
    expect($links[$p->id])->toHaveCount(1)->and($links[$p->id][0]['url'])->toBe('https://app.hubspot.com/contacts/21358298/record/0-3/123456789');
    $this->actingAs(v308Actor())->get(route('proposals.index', ['hist_status' => 'discarded']))->assertOk()->assertSee($links[$p->id][0]['url'])->assertSee('Retirar proposta da lista');
});

it('lista negócios distintos sem duplicar o mesmo vínculo e ignora evidência antiga superada', function (): void {
    config(['services.hubspot.portal_id' => '21358298']);
    $deal = HubSpotDeal::query()->create(['hubspot_id' => '123456701', 'name' => 'Vínculo manual']);
    $p = v308Proposal(['hubspot_deal_id' => $deal->id]);
    v308Event($p, ProposalAttachmentAcceptanceV29::EVENT, ['attachments' => [['deal_id' => '987654321', 'deal_name' => 'Anterior']]]);
    v308Event($p, ProposalCommercialStatusV30::PREFIX.'waiting', ['state' => 'waiting', 'attachments' => [
        ['deal_id' => '123456701', 'deal_name' => 'Mesmo negócio'], ['deal_id' => '123456702', 'deal_name' => 'Outro negócio'], ['deal_id' => 'https://example.com', 'deal_name' => 'Inválido'],
    ]]);
    expect(ProposalListActionsV308::dealLinks([$p])[$p->id])->toHaveCount(2);
    v308Event($p, ProposalCommercialStatusV30::PREFIX.'pending', ['state' => 'pending', 'attachments' => []]);
    $links = ProposalListActionsV308::dealLinks([$p])[$p->id];
    expect($links)->toHaveCount(1)->and($links[0]['source'])->toBe('Vínculo cadastrado')->and($links[0]['url'])->toEndWith('/123456701');
    $noLink = v308Proposal();
    expect(ProposalListActionsV308::dealLinks([$noLink])[$noLink->id])->toBe([]);
    config(['services.hubspot.portal_id' => 'https://example.com']);
    expect(ProposalListActionsV308::dealLinks([$p]))->toBe([]);
});

it('mantém arquivadas fora dos indicadores também na lista do vendedor', function (): void {
    Storage::fake('local');
    $p = v308Proposal(['client_name' => 'Empresa arquivada V308']);
    app(ProposalListActionsV308::class)->setArchived(v308Actor(), $p, true);
    $this->actingAs(v308Actor(User::ROLE_SELLER))->get(route('proposals.index'))->assertOk()->assertDontSee('Empresa arquivada V308');
    $this->get(route('proposals.index', ['status' => 'archived']))->assertOk()->assertSee('Empresa arquivada V308')->assertDontSee('Confirmar restauração');
});
