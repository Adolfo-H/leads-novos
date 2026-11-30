<?php

// EC_REVISION_GROUP_V304

use App\Models\EcProposal;
use App\Models\User;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalRevisionListV304;
use App\Services\Proposals\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function v304Actor(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

function v304Original(): EcProposal
{
    return EcProposal::query()->create([
        'public_id' => (string) Str::uuid(), 'origin' => 'new', 'status' => 'issued',
        'client_name' => 'Empresa V304', 'service_codes' => ['ACOMPANHAMENTO'],
        'proposal_numbers' => ['ACOMPANHAMENTO' => 1059], 'price_date' => '2026-11-30',
        'issued_on' => '2026-11-30', 'recurring_total' => 1600, 'recurring_from' => '2025-11-01',
        'recurring_to' => '2026-10-31', 'license_status' => 'ATIVO', 'monthly_final' => '636.00',
        'one_time_final' => '0.00', 'price_snapshot' => ['items' => ['ACOMPANHAMENTO' => ['quantity' => 133, 'monthly' => '636.00', 'implementation' => '0.00', 'net' => '564.45', 'tax_total' => '71.55', 'tiers' => []]]],
    ]);
}

it('mostra uma linha por família e preserva os status e PDFs de cada versão', function (): void {
    Storage::fake('local');
    $actor = v304Actor();
    $original = v304Original();
    $revision = app(ProposalWorkflow::class)->createRevision($actor, $original);
    $reader = app(HistoricalProposalReadModel::class);
    $list = $reader->listing(Request::create('/propostas'));
    expect($list['counts']['total'])->toBe(1)->and($list['counts']['draft'])->toBe(0)
        ->and($list['page']->total())->toBe(1)->and((int) $list['page']->items()[0]->id)->toBe((int) $original->id)
        ->and((int) $list['page']->items()[0]->getAttribute('pending_revisions_v304'))->toBe(1);
    $revision->forceFill(['status' => 'sent', 'issued_on' => '2026-11-30'])->save();
    foreach ([[$original, 'original-v304.pdf'], [$revision, 'rev1-v304.pdf']] as [$version, $name]) {
        $data = '%PDF-1.4 '.$name;
        $path = 'proposals/test/'.$name;
        Storage::disk('local')->put($path, $data);
        $version->documents()->create(['kind' => 'proposal_pdf', 'service' => 'ACOMPANHAMENTO', 'storage_path' => $path, 'original_name' => $name, 'mime' => 'application/pdf', 'sha256' => hash('sha256', $data), 'bytes' => strlen($data)]);
    }
    $list = $reader->listing(Request::create('/propostas', 'GET', ['hist_q' => '1059']));
    expect($list['counts']['total'])->toBe(1)->and($list['counts']['sent'])->toBe(1)
        ->and($list['page']->total())->toBe(1)->and((int) $list['page']->items()[0]->id)->toBe((int) $revision->id)
        ->and($original->refresh()->status)->toBe('issued')->and(EcProposal::query()->count())->toBe(2)
        ->and($revision->proposal_numbers)->toBe($original->proposal_numbers)
        ->and(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
    $this->actingAs($actor)->get(route('proposals.index'))->assertOk()->assertSee('REV1');
    $this->get(route('proposals.show', $revision))->assertOk()->assertSee('Informações da proposta')->assertSee('Memória de cálculo')->assertSee('Versões da proposta')->assertSee('R$ 636,00')->assertSee('01/11/2025')->assertSee('Original')->assertSee('rev1-v304.pdf')->assertDontSee('original-v304.pdf')->assertDontSee('Duplicar como novo');
    $this->get(route('proposals.show', $original))->assertOk()->assertSee('Ver versão atual')->assertSee('original-v304.pdf');
    Storage::disk('local')->assertExists(['proposals/test/original-v304.pdf', 'proposals/test/rev1-v304.pdf']);
    expect(DB::table('ec_proposal_documents')->count())->toBe(2);
});

it('reutiliza o rascunho de revisão e não une registros independentes com o mesmo número', function (): void {
    $actor = v304Actor();
    $original = v304Original();
    $workflow = app(ProposalWorkflow::class);
    $one = $workflow->createRevision($actor, $original);
    $two = $workflow->createRevision($actor, $original);
    expect((int) $one->id)->toBe((int) $two->id)->and(EcProposal::query()->count())->toBe(2);
    $other = v304Original();
    expect(ProposalRevisionListV304::versions($original)->count())->toBe(2)
        ->and(ProposalRevisionListV304::versions($other)->count())->toBe(1)
        ->and(app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas'))['counts']['total'])->toBe(2);
});

it('aplica o filtro comercial na versão atual e não transfere o aceite da anterior', function (): void {
    $actor = v304Actor();
    $original = v304Original();
    $original->forceFill(['status' => 'accepted'])->save();
    $revision = app(ProposalWorkflow::class)->createRevision($actor, $original);
    $revision->forceFill(['status' => 'issued'])->save();
    $reader = app(HistoricalProposalReadModel::class);
    $filtered = $reader->listing(Request::create('/propostas', 'GET', ['hist_status' => 'accepted']));
    expect($filtered['page']->total())->toBe(0)->and($filtered['counts']['total'])->toBe(1)
        ->and($original->refresh()->status)->toBe('accepted');
    $seller = User::factory()->create(['email_verified_at' => now()]);
    $seller->forceFill(['commercial_role' => User::ROLE_SELLER])->save();
    $this->actingAs($seller)->get(route('proposals.index'))->assertOk()->assertSee('REV1');
});
