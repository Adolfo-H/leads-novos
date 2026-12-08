<?php

use App\Jobs\EnrichImportItem;
use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use App\Models\User;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

it('renders the imports page', function () {
    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $this
        ->actingAs($user)
        ->get(route('imports.index'))
        ->assertSuccessful()
        ->assertSee('Importações')
        ->assertSee('Processar CNPJs');
});

it('processes a pasted cnpj list', function () {
    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $base = '112223330002';

    $validCnpj =
        $base
        .Cnpj::calculateCheckDigits(
            $base
        );

    Livewire::actingAs($user)
        ->test('pages::imports.index')
        ->set(
            'input',
            $validCnpj
            ."\n00.000.000/0000-00"
        )
        ->call('process')
        ->assertHasNoErrors()
        ->assertSee('Resultado do lote')
        ->assertSee('Válidos')
        ->assertSee('Inválidos');

    expect(
        ImportBatch::query()
            ->count()
    )->toBe(1);

    expect(
        ImportItem::query()
            ->count()
    )->toBe(2);
});

it('shows the configured row limit as an input error', function () {
    config([
        'prospector.imports.max_rows' => 1,
    ]);

    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test('pages::imports.index')
        ->set('input', "invalid-1\ninvalid-2")
        ->call('process')
        ->assertHasErrors(['input'])
        ->assertSee(
            'O lote excede o limite de 1 registros por importação.'
        );

    expect(ImportBatch::query()->count())->toBe(0);
});

it('does not allow guests to access imports', function () {
    $this
        ->get(route('imports.index'))
        ->assertRedirect(route('login'));
});

it('queues ready cnpjs from the imports page', function () {
    Queue::fake();

    config([
        'services.apibrasil.token' => 'fake-token',
    ]);

    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $base = '334445550001';

    $cnpj =
        $base
        .Cnpj::calculateCheckDigits(
            $base
        );

    $component =
        Livewire::actingAs($user)
            ->test(
                'pages::imports.index'
            )
            ->set(
                'input',
                $cnpj
            )
            ->call('process')
            ->assertHasNoErrors()
            ->call('queueCurrentBatch')
            ->assertHasNoErrors()
            ->assertSee(
                'wire:poll.5s="refreshCurrentBatch"',
                escape: false
            );

    expect(
        ImportItem::query()
            ->firstOrFail()
            ->status
    )->toBe('queued');

    Queue::assertPushed(
        EnrichImportItem::class,
        1
    );
});

it('shows commercial alerts for CRM conflicts', function () {
    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $company = Company::query()->create([
        'cnpj_root' => '11222333',

        'corporate_name' => 'Empresa com Divergência CRM',
    ]);

    $company->crmCheck()->create([
        'provider' => 'hubspot',

        'status' => 'client',

        'lifecycle_stage' => 'opportunity',

        'contacted_count' => 10,

        'associated_deals_count' => 2,

        'metadata' => [
            'status_source' => 'exportcontrol_customer_registry',

            'crm_checked' => true,

            'crm_reported_status' => 'opportunity',

            'crm_conflict' => true,
        ],

        'checked_at' => now(),
    ]);

    $batch = ImportBatch::query()->create([
        'user_id' => $user->id,

        'source_type' => 'manual',

        'status' => 'completed',

        'total_rows' => 1,

        'valid_rows' => 1,

        'processed_rows' => 1,
    ]);

    ImportItem::query()->create([
        'import_batch_id' => $batch->id,

        'row_number' => 1,

        'raw_cnpj' => '11.222.333/0001-81',

        'normalized_cnpj' => '11222333000181',

        'status' => 'completed',

        'company_id' => $company->id,

        'metadata' => [
            'provider' => 'receita-local',

            'group_enrichment' => true,

            'crm' => [
                'checked' => true,

                'status' => 'client',
            ],
        ],
    ]);

    Livewire::actingAs($user)
        ->test(
            'pages::imports.index'
        )
        ->set(
            'batchId',
            $batch->id
        )
        ->assertSee('Alertas')
        ->assertSee(
            'Divergência CRM'
        )
        ->assertSee(
            'Prospector: Cliente'
        )
        ->assertSee(
            'HubSpot: Oportunidade'
        );
});

it('recovers a stale import automatically when the imports page polls', function () {
    Queue::fake();

    $user =
        User::factory()->create([
            'email_verified_at' => now(),
        ]);

    $batch =
        ImportBatch::query()
            ->create([
                'user_id' => $user->id,

                'source_type' => 'manual',

                'status' => 'processing',

                'total_rows' => 1,

                'valid_rows' => 1,

                'processed_rows' => 0,
            ]);

    $base =
        '778899660001';

    $cnpj =
        $base
        .Cnpj::calculateCheckDigits(
            $base
        );

    $item =
        ImportItem::query()
            ->create([
                'import_batch_id' => $batch->id,

                'row_number' => 1,

                'raw_cnpj' => $cnpj,

                'normalized_cnpj' => $cnpj,

                'status' => 'queued',
            ]);

    /*
     * Simula o caso real:
     *
     * banco diz "queued",
     * mas o item está parado
     * há muito tempo.
     */
    DB::table(
        'import_items'
    )
        ->where(
            'id',
            $item->id
        )
        ->update([
            'updated_at' => now()
                ->subMinutes(30),
        ]);

    Livewire::actingAs(
        $user
    )
        ->test(
            'pages::imports.index'
        )
        ->set(
            'batchId',
            $batch->id
        )
        ->call(
            'refreshCurrentBatch'
        )
        ->assertHasNoErrors();

    $item->refresh();

    expect(
        $item->status
    )->toBe(
        'queued'
    );

    expect(
        data_get(
            $item->metadata,
            'queue.recovery_count'
        )
    )->toBe(1);

    expect(
        data_get(
            $item->metadata,
            'queue.previous_status'
        )
    )->toBe(
        'queued'
    );

    Queue::assertPushed(
        EnrichImportItem::class,
        fn (
            EnrichImportItem $job
        ): bool => $job->importItemId
                === $item->id
    );
});

it('shows whether imported companies are eligible for export research', function () {
    $user =
        User::factory()->create([
            'email_verified_at' => now(),
        ]);

    $eligibleCompany =
        Company::query()->create([
            'cnpj_root' => '11110000',

            'corporate_name' => 'Empresa Elegível Pesquisa Teste',
        ]);

    $blockedCompany =
        Company::query()->create([
            'cnpj_root' => '22220000',

            'corporate_name' => 'Empresa Bloqueada Pesquisa Teste',
        ]);

    $batch =
        ImportBatch::query()->create([
            'user_id' => $user->id,

            'source_type' => 'manual',

            'status' => 'completed',

            'total_rows' => 2,

            'valid_rows' => 2,

            'processed_rows' => 2,
        ]);

    ImportItem::query()->create([
        'import_batch_id' => $batch->id,

        'row_number' => 1,

        'raw_cnpj' => '11110000000100',

        'normalized_cnpj' => '11110000000100',

        'status' => 'completed',

        'company_id' => $eligibleCompany->id,

        'metadata' => [
            'export_research_eligibility' => [
                'eligible' => true,

                'reason' => 'eligible',

                'message' => 'Empresa elegível para pesquisa automática.',
            ],
        ],
    ]);

    ImportItem::query()->create([
        'import_batch_id' => $batch->id,

        'row_number' => 2,

        'raw_cnpj' => '22220000000100',

        'normalized_cnpj' => '22220000000100',

        'status' => 'completed',

        'company_id' => $blockedCompany->id,

        'metadata' => [
            'export_research_eligibility' => [
                'eligible' => false,

                'reason' => 'low_icp',

                'message' => 'Empresa não possui ICP suficiente para pesquisa automática.',
            ],
        ],
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::actingAs(
        $user
    )
        ->test(
            'pages::imports.index'
        )
        ->set(
            'batchId',
            $batch->id
        )
        ->assertSee(
            'Pesquisa de exportação elegível'
        )
        ->assertSee(
            'Pesquisa de exportação bloqueada'
        )
        ->assertSee(
            'Empresa não possui ICP suficiente para pesquisa automática.'
        );

    $establishmentQueries = collect(DB::getQueryLog())
        ->filter(
            static function (array $query): bool {
                $sql = mb_strtolower(ltrim($query['query']));

                return str_starts_with($sql, 'select')
                    && str_contains($sql, 'establishments');
            }
        )
        ->count();

    $historyCountQueries = collect(DB::getQueryLog())
        ->filter(
            static function (array $query): bool {
                $sql = mb_strtolower(ltrim($query['query']));

                return str_starts_with($sql, 'select')
                    && str_contains($sql, 'count(*)')
                    && str_contains($sql, 'import_batches');
            }
        )
        ->count();

    DB::disableQueryLog();

    expect($establishmentQueries)->toBe(0);
    expect($historyCountQueries)->toBe(0);
});
