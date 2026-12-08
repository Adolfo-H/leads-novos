<?php

use App\Models\Company;
use App\Models\CompanyCrmCheck;
use App\Models\ImportBatch;
use App\Services\CrmReprospectingPolicyService;
use App\Services\ProspectingEngineService;
use App\Services\ProspectingRunSummaryService;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function audit05Candidate(string $root): array
{
    $base = $root.'0001';

    return ['cnpj_root' => $root, 'cnpj' => $base.Cnpj::calculateCheckDigits($base), 'corporate_name' => 'Empresa de teste '.$root];
}

function audit05Page(array $items, int $sourceRows, string $version = 'audit-05'): array
{
    return ['items' => $items, 'source_row_count' => $sourceRows, 'dataset_version' => $version, 'filters' => ['exclude_simples_mei' => true]];
}

beforeEach(function (): void {
    config(['services.receita_local.base_url' => 'http://receita-data:8000']);
    Http::preventStrayRequests();
});

it('stops discovery after the first full page when enough new roots are found', function (): void {
    $items = array_map(static fn (int $i): array => audit05Candidate((string) (10000000 + $i)), range(1, 100));
    Http::fake(['receita-data:8000/prospects*' => Http::sequence()->push(audit05Page($items, 100))]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $preview = app(ProspectingEngineService::class)->preview(50, ['MT'], ['4622200']);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($preview['items'])->toHaveCount(50)
        ->and($preview['items'][0]['cnpj_root'])->toBe('10000001')
        ->and($preview['items'][49]['cnpj_root'])->toBe('10000050')
        ->and($preview['discovered_count'])->toBe(100)
        ->and($preview['known_count'])->toBe(0)
        ->and($queries)->toHaveCount(2);
    Http::assertSentCount(1);
});

it('preserves roots and raw pagination across pages with duplicates and fiscal exclusions', function (): void {
    $known = '00112233';
    $alpha = 'AB12CD34';
    $numeric = '87654321';
    Company::query()->create(['cnpj_root' => $known, 'corporate_name' => 'Conhecida']);
    Http::fake(['receita-data:8000/prospects*' => Http::sequence()
        ->push(audit05Page([], 50))
        ->push(audit05Page([audit05Candidate($known), audit05Candidate($alpha)], 50))
        ->push(audit05Page([audit05Candidate($known), audit05Candidate($alpha), audit05Candidate($numeric)], 3))]);

    $preview = app(ProspectingEngineService::class)->preview(2, ['MT'], ['4622200']);

    expect(array_column($preview['items'], 'cnpj_root'))->toBe([$alpha, $numeric])
        ->and($preview['discovered_count'])->toBe(3)
        ->and($preview['known_count'])->toBe(1);
    Http::assertSentCount(3);
    Http::assertSent(static fn ($request): bool => str_contains($request->url(), 'offset=100') && str_contains($request->url(), 'dataset_version=audit-05'));
});

it('rejects a different dataset version even if the second page returns HTTP 200', function (): void {
    Http::fake(['receita-data:8000/prospects*' => Http::sequence()
        ->push(audit05Page([], 50, 'first'))
        ->push(audit05Page([audit05Candidate('AB12CD34')], 1, 'second'))]);

    expect(fn () => app(ProspectingEngineService::class)->preview(1, ['MT'], ['4622200']))
        ->toThrow(RuntimeException::class, 'A competência da Receita mudou durante a paginação');
    Http::assertSentCount(2);
});

it('counts repeated company rows and empty batches without loading the prospecting graph', function (): void {
    $company = Company::query()->create(['cnpj_root' => 'AB12CD34', 'corporate_name' => 'Empresa teste']);
    $company->crmCheck()->create(['provider' => 'hubspot', 'status' => 'opportunity', 'checked_at' => now()]);
    $company->sdrScore()->create(['score' => 80, 'priority' => 'high', 'label' => 'Alta', 'is_eligible' => true, 'is_provisional' => false, 'version' => 'test', 'factors' => [], 'calculated_at' => now()]);
    $company->exportIntelligence()->create(['direct_status' => 'yes', 'research_status' => 'completed']);
    $batch = ImportBatch::query()->create(['source_type' => 'prospecting', 'status' => 'completed']);
    foreach ([1, 2] as $row) {
        $batch->items()->create(['row_number' => $row, 'raw_cnpj' => 'AB12CD34000100', 'status' => 'completed', 'company_id' => $company->id]);
    }
    $batch->items()->create(['row_number' => 3, 'raw_cnpj' => 'inválido', 'status' => 'failed']);
    $empty = ImportBatch::query()->create(['source_type' => 'prospecting', 'status' => 'ready']);
    ImportBatch::query()->create(['source_type' => 'manual', 'status' => 'completed']);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $runs = app(ProspectingRunSummaryService::class)->recent();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect(array_column($runs, 'id'))->toBe([$empty->id, $batch->id])->and($queries)->toHaveCount(2);
    foreach (['lead_count', 'crm_blocked_count', 'researched_count', 'export_identified_count'] as $field) {
        expect($runs[0][$field])->toBe(0)->and($runs[1][$field])->toBe(2);
    }
    expect($runs[0]['failed_count'])->toBe(0)->and($runs[1]['failed_count'])->toBe(1);
});

it('does not release a prospect with a newer HubSpot company activity', function (): void {
    $this->freezeTime();
    config(['prospector.crm.reprospecting_after_days' => 90]);
    $recent = now()->subDays(5);
    $crm = new CompanyCrmCheck([
        'status' => 'prospected',
        'last_contacted_at' => now()->subDays(150),
        'metadata' => ['hubspot_company_records' => [['last_activity_at' => $recent->toIso8601String()]]],
    ]);

    $policy = app(CrmReprospectingPolicyService::class)->evaluate($crm);
    expect($policy['eligible'])->toBeFalse()->and($policy['reason'])->toBe('cooldown_active')
        ->and($policy['last_activity_at'])->toBe($recent->toIso8601String());
});
