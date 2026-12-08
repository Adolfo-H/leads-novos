<?php

use App\Jobs\EnrichImportItem;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use App\Services\ImportQueueService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

function audit05ImportItem(string $status = 'ready'): ImportItem
{
    $batch = ImportBatch::query()->create(['source_type' => 'manual', 'status' => 'processing']);

    return $batch->items()->create(['row_number' => 1, 'raw_cnpj' => 'AB12CD34000100', 'status' => $status]);
}

it('does not enqueue a ready row which another dispatcher claimed after selection', function (): void {
    Queue::fake();
    $item = audit05ImportItem();
    $batch = $item->batch;
    $changed = false;
    Event::listen('eloquent.retrieved: '.ImportItem::class, function (ImportItem $selected) use ($item, &$changed): void {
        if ($changed || $selected->id !== $item->id) {
            return;
        }
        $changed = true;
        DB::table('import_items')->where('id', $selected->id)->update(['status' => 'queued', 'metadata' => json_encode(['queue' => ['claim_token' => 'other']])]);
    });

    expect(app(ImportQueueService::class)->dispatchReady($batch))->toBe(0)
        ->and(data_get($item->refresh()->metadata, 'queue.claim_token'))->toBe('other');
    Queue::assertNothingPushed();
});

it('does not reopen a stale processing row completed after selection', function (): void {
    Queue::fake();
    $item = audit05ImportItem('processing');
    $batch = $item->batch;
    DB::table('import_items')->where('id', $item->id)->update(['updated_at' => now()->subHour()]);
    $changed = false;
    Event::listen('eloquent.retrieved: '.ImportItem::class, function (ImportItem $selected) use ($item, &$changed): void {
        if ($changed || $selected->id !== $item->id) {
            return;
        }
        $changed = true;
        DB::table('import_items')->where('id', $selected->id)->update(['status' => 'completed', 'updated_at' => now()]);
    });

    expect(app(ImportQueueService::class)->recoverStale($batch))->toBe(0)
        ->and($item->refresh()->status)->toBe('completed');
    Queue::assertNothingPushed();
});

it('does not repeat recovery of a queued row whose timestamp changed after selection', function (): void {
    Queue::fake();
    $item = audit05ImportItem('queued');
    $batch = $item->batch;
    DB::table('import_items')->where('id', $item->id)->update(['updated_at' => now()->subHour()]);
    $changed = false;
    Event::listen('eloquent.retrieved: '.ImportItem::class, function (ImportItem $selected) use ($item, &$changed): void {
        if ($changed || $selected->id !== $item->id) {
            return;
        }
        $changed = true;
        DB::table('import_items')->where('id', $selected->id)->update(['updated_at' => now(), 'metadata' => json_encode(['queue' => ['claim_token' => 'other-recovery']])]);
    });

    expect(app(ImportQueueService::class)->recoverStale($batch))->toBe(0)
        ->and(data_get($item->refresh()->metadata, 'queue.claim_token'))->toBe('other-recovery');
    Queue::assertNothingPushed();
});

it('restores only its own queued reservation when dispatch fails', function (): void {
    $item = audit05ImportItem();
    $batch = $item->batch;
    $this->mock(Dispatcher::class, function ($mock): void {
        $mock->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('falha de teste'));
    });

    expect(app(ImportQueueService::class)->dispatchReady($batch))->toBe(0)
        ->and($item->refresh()->status)->toBe('ready')
        ->and(data_get($item->metadata, 'queue.last_dispatch_error'))->toBe('falha de teste');
});

it('does not overwrite a completed row if dispatch throws after worker progress', function (): void {
    $item = audit05ImportItem();
    $batch = $item->batch;
    $this->mock(Dispatcher::class, function ($mock) use ($item): void {
        $mock->shouldReceive('dispatch')->once()->andReturnUsing(function (EnrichImportItem $job) use ($item): never {
            expect($job->importItemId)->toBe($item->id);
            DB::table('import_items')->where('id', $item->id)->update(['status' => 'completed', 'metadata' => json_encode(['finished' => true])]);
            throw new RuntimeException('falha de confirmação do dispatcher');
        });
    });

    expect(app(ImportQueueService::class)->dispatchReady($batch))->toBe(0)
        ->and($item->refresh()->status)->toBe('completed')->and($item->metadata)->toBe(['finished' => true]);
});

it('keeps the batch completed when a synchronous job finishes before dispatch returns', function (): void {
    $item = audit05ImportItem();
    $batch = $item->batch;
    $this->mock(Dispatcher::class, function ($mock) use ($item): void {
        $mock->shouldReceive('dispatch')->once()->andReturnUsing(function () use ($item): void {
            DB::table('import_items')->where('id', $item->id)->update(['status' => 'completed']);
        });
    });

    expect(app(ImportQueueService::class)->dispatchReady($batch))->toBe(1)
        ->and($batch->refresh()->status)->toBe('completed')
        ->and($batch->processed_rows)->toBe(1);
});
