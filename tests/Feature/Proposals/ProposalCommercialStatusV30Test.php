<?php

use App\Models\EcProposal;
use App\Services\Proposals\HistoricalProposalReadModel;
use App\Services\Proposals\ProposalAttachmentAcceptanceV29;
use App\Services\Proposals\ProposalCommercialStatusV30;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** @return array{EcProposal,array<string,mixed>} */
function v30Fixture(string $stage = 'closedwon', string $status = 'imported', string $origin = 'imported', array $codes = ['NFSE'], string $kind = 'historical_pdf', string $service = 'NFSE'): array
{
    $p = EcProposal::query()->create(['public_id' => (string) Str::uuid(), 'origin' => $origin, 'status' => $status, 'client_name' => 'Cliente de teste', 'service_codes' => $codes, 'monthly_final' => '180.00']);
    $raw = '%PDF-1.4 teste '.Str::random(16);
    $path = 'proposals/test/'.Str::uuid().'.pdf';
    $sha = hash('sha256', $raw);
    Storage::disk('local')->put($path, $raw);
    $id = DB::table('ec_proposal_documents')->insertGetId(['proposal_id' => $p->id, 'kind' => $kind, 'service' => $service, 'storage_path' => $path, 'original_name' => 'proposta.pdf', 'sha256' => $sha, 'bytes' => strlen($raw), 'mime' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]);

    return [$p, ['document_id' => $id, 'proposal_id' => $p->id, 'sha256' => $sha, 'remote_sha256' => $sha, 'match_method' => 'sha256', 'deal_id' => (string) (100000 + $p->id), 'deal_name' => 'Negócio teste', 'stage' => $stage, 'file_id' => '994001', 'activity_type' => 'notes', 'activity_id' => '994002', 'storage_path' => $path]];
}

/** @param list<array<string,mixed>> $matches
 * @return array<string,mixed>
 */
function v30Report(array $matches, bool $complete = true): array
{
    $deals = [];
    foreach ($matches as $m) {
        $deals[$m['deal_id']] = ['id' => $m['deal_id'], 'stage' => $m['stage']];
    }

    return ['version' => 30, 'checked_at' => '2026-11-30T12:00:00Z', 'complete' => $complete, 'matches' => $matches, 'deals' => array_values($deals), 'conflicts' => [], 'candidates' => [], 'errors' => [], 'local_invalid' => []];
}

it('classifica todas as etapas por anexo e mantém a emissão e o aceite formal intactos', function (): void {
    Storage::fake('local');
    $svc = app(ProposalCommercialStatusV30::class);
    $matches = [];
    $proposals = [];
    foreach (['closedwon' => 'accepted', 'closedlost' => 'declined', 'decisionmakerboughtin' => 'presented', '13185626' => 'waiting', '13185627' => 'discarded', '13185628' => 'out_of_focus'] as $stage => $state) {
        [$p, $m] = v30Fixture((string) $stage);
        $matches[] = $m;
        $proposals[$state] = $p;
    }
    $report = v30Report($matches);
    expect($svc->process($report, false)['changed'])->toBe(0)->and(DB::table('ec_proposal_events')->count())->toBe(0);
    expect($svc->process($report, true)['changed'])->toBe(6)->and($svc->process($report, true)['changed'])->toBe(0);
    foreach ($proposals as $state => $p) {
        expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe($state)->and($p->refresh()->status)->toBe('imported')->and($p->accepted_at)->toBeNull()->and((string) $p->monthly_final)->toBe('180.00');
        $data = app(HistoricalProposalReadModel::class)->listing(Request::create('/propostas', 'GET', ['hist_status' => $state]));
        expect($data['counts'][$state])->toBe(1)->and($data['page']->total())->toBe(1);
    }
    expect(DB::table('ec_proposal_number_ledger')->count())->toBe(0);
});

it('não classifica o mesmo documento em etapas comerciais conflitantes', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture();
    $other = array_replace($m, ['deal_id' => '999900', 'stage' => 'closedlost']);
    $r = app(ProposalCommercialStatusV30::class)->process(v30Report([$m, $other]), true);
    expect($r['classified'])->toBe([])->and($r['changed'])->toBe(0)->and(ProposalCommercialStatusV30::evidence((int) $p->id))->toBeNull();
});

it('preserva a decisão anterior durante leitura parcial e pode atualizar com leitura integral', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture();
    $svc = app(ProposalCommercialStatusV30::class);
    $svc->process(v30Report([$m]), true);
    $m['stage'] = 'closedlost';
    expect($svc->process(v30Report([$m], false), true)['changed'])->toBe(0)->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('accepted');
    expect($svc->process(v30Report([$m]), true)['changed'])->toBe(1)->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('declined');
});

it('não presume recusa ou aceite quando não existe documento integral', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture('closedwon', 'issued', 'new', ['NFSE', 'DFE'], 'proposal_pdf');
    $r = app(ProposalCommercialStatusV30::class)->process(v30Report([$m]), true);
    expect($r['classified'])->toBe([])->and($r['changed'])->toBe(0)->and(ProposalCommercialStatusV30::effective((int) $p->id, 'issued'))->toBe('issued');
});

it('mantém o aceite formal quando o negócio foi recusado no CRM', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture('closedlost', 'accepted');
    $r = app(ProposalCommercialStatusV30::class)->process(v30Report([$m]), true);
    expect($r['classified'])->toBe([])->and($r['pending'])->toHaveCount(1)->and($p->refresh()->status)->toBe('accepted');
});

it('bloqueia alterações do original durante a conferência', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture();
    Storage::disk('local')->put($m['storage_path'], 'alterado');
    expect(fn () => app(ProposalCommercialStatusV30::class)->process(v30Report([$m]), true))->toThrow(RuntimeException::class);
    expect(ProposalCommercialStatusV30::evidence((int) $p->id))->toBeNull();
});

it('mantém evidência antiga e retira apenas sua projeção quando a leitura integral não a confirma', function (): void {
    Storage::fake('local');
    [$p, $m] = v30Fixture();
    $svc = app(ProposalCommercialStatusV30::class);
    DB::table('ec_proposal_events')->insert(['proposal_id' => $p->id, 'event' => ProposalAttachmentAcceptanceV29::EVENT, 'metadata' => '{}', 'actor_id' => null, 'created_at' => now()]);
    expect(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('accepted');
    expect($svc->process(v30Report([], false), true)['changed'])->toBe(0);
    expect($svc->process(v30Report([]), true)['changed'])->toBe(1)->and(ProposalCommercialStatusV30::effective((int) $p->id, 'imported'))->toBe('imported')->and(ProposalAttachmentAcceptanceV29::verified((int) $p->id))->toBeTrue();
});
