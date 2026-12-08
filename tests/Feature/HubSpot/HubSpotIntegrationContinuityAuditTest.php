<?php

use App\Jobs\ProcessHubSpotWebhookEvent;
use App\Jobs\RefreshCompanyFromHubSpot;
use App\Models\Company;
use App\Models\HubSpotCompany;
use App\Models\HubSpotContact;
use App\Models\HubSpotRefreshItem;
use App\Models\HubSpotRefreshRun;
use App\Models\HubSpotWebhookEvent;
use App\Services\HubSpotRefreshRunService;
use App\Services\HubSpotWebhookMirrorSyncService;
use App\Services\HubSpotWebhookQueueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config([
        'services.hubspot.access_token' => 'test-token',
        'services.hubspot.base_url' => 'https://api.hubapi.com',
        'services.hubspot.http_retry_attempts' => 1,
    ]);
    Http::preventStrayRequests();
});

function audit06MirrorIds(): array
{
    return (new ReflectionMethod(HubSpotWebhookMirrorSyncService::class, 'associationIds'))
        ->invoke(app(HubSpotWebhookMirrorSyncService::class), 'contacts', 'audit-06', 'companies');
}

it('rejects incomplete or malformed mirror association snapshots', function (array $payload): void {
    Http::fake(['*' => Http::response($payload)]);

    expect(fn () => audit06MirrorIds())->toThrow(RuntimeException::class);
})->with([
    'invalid list' => [['results' => ['key' => ['toObjectId' => '1']]]],
    'invalid entry' => [['results' => [false]]],
    'missing id' => [['results' => [[]]]],
    'boolean id' => [['results' => [['toObjectId' => true]]]],
    'null paging' => [['results' => [], 'paging' => null]],
    'missing cursor' => [['results' => [], 'paging' => ['next' => []]]],
    'empty cursor' => [['results' => [], 'paging' => ['next' => ['after' => ' ']]]],
]);

it('preserves known company links if a later mirror page returns 404', function (): void {
    $company = HubSpotCompany::query()->create(['hubspot_id' => 'existing-06', 'name' => 'Empresa conhecida']);
    $contact = HubSpotContact::query()->create(['hubspot_id' => 'contact-06']);
    $contact->companies()->attach($company->id);

    Http::fake(['*' => Http::sequence()
        ->push(['results' => [['toObjectId' => 'existing-06']], 'paging' => ['next' => ['after' => 'next']]])
        ->push([], 404)]);

    $method = new ReflectionMethod(HubSpotWebhookMirrorSyncService::class, 'syncContactAssociations');
    expect(fn () => $method->invoke(app(HubSpotWebhookMirrorSyncService::class), $contact))
        ->toThrow(RuntimeException::class)
        ->and($contact->companies()->pluck('hubspot_companies.id')->all())->toBe([$company->id]);
    Http::assertSentCount(2);
});

it('preserves valid cursor zero and deduplicates mirror association pages', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push(['results' => [['toObjectId' => '1']], 'paging' => ['next' => ['after' => 0]]])
        ->push(['results' => [['toObjectId' => '1'], ['toObjectId' => '2']]])]);

    expect(audit06MirrorIds())->toBe(['1', '2']);
    Http::assertSentCount(2);
});

it('still supports a first-page missing mirror object', function (): void {
    Http::fake(['*' => Http::response([], 404)]);

    expect(audit06MirrorIds())->toBe([]);
    Http::assertSentCount(1);
});

it('rejects a success response without a valid properties object before writing mirror data', function (array $payload): void {
    $contact = HubSpotContact::query()->create(['hubspot_id' => 'contact-invalid-06', 'first_name' => 'Preservado']);
    Http::fake(['*' => Http::response($payload)]);

    $method = new ReflectionMethod(HubSpotWebhookMirrorSyncService::class, 'syncContact');
    expect(fn () => $method->invoke(app(HubSpotWebhookMirrorSyncService::class), $contact->hubspot_id))
        ->toThrow(RuntimeException::class)
        ->and($contact->refresh()->first_name)->toBe('Preservado');
})->with([
    'missing properties' => [['id' => 'contact-invalid-06']],
    'invalid properties' => [['properties' => 'invalid']],
    'list properties' => [['properties' => ['not a map']]],
]);

it('renews an old queued webhook reservation even when its status does not change', function (): void {
    Queue::fake();
    $event = HubSpotWebhookEvent::query()->create([
        'event_key' => hash('sha256', 'audit06-queued'),
        'subscription_type' => 'object.propertyChange',
        'object_type' => 'unknown',
        'object_id' => 'audit06-queued',
        'status' => 'queued',
        'attempts' => 1,
        'payload' => [],
    ]);
    DB::table('hubspot_webhook_events')->where('id', $event->id)->update(['updated_at' => now()->subHour()]);

    $service = app(HubSpotWebhookQueueService::class);
    expect($service->recover()['queued'])->toBe(1)
        ->and($event->refresh()->updated_at)->toBeGreaterThan(now()->subMinute())
        ->and($service->recover()['selected'])->toBe(0);
    Queue::assertPushed(ProcessHubSpotWebhookEvent::class, 1);
});

function audit06RefreshItem(string $status = 'queued', string $runStatus = 'running'): HubSpotRefreshItem
{
    $company = Company::query()->create(['cnpj_root' => '98989898', 'corporate_name' => 'Empresa Audit 06']);
    $run = HubSpotRefreshRun::query()->create([
        'scope' => 'bulk', 'status' => $runStatus, 'total' => 1,
        'processed' => 0, 'changed' => 0, 'unchanged' => 0, 'failed' => 0,
        'started_at' => now()->subHour(),
    ]);
    $item = HubSpotRefreshItem::query()->create([
        'run_id' => $run->id, 'company_id' => $company->id, 'status' => $status,
    ]);
    DB::table('hubspot_refresh_items')->where('id', $item->id)->update(['updated_at' => now()->subHour()]);

    return $item->refresh();
}

it('reserves a stale bulk item only once for the same recovery cutoff', function (): void {
    $item = audit06RefreshItem();
    $runs = app(HubSpotRefreshRunService::class);
    $cutoff = now()->subMinutes(20);

    expect($runs->reserveStaleItem($item->id, $cutoff))->toBeTrue()
        ->and($runs->reserveStaleItem($item->id, $cutoff))->toBeFalse();
});

it('does not reserve or start an item that finished since selection', function (): void {
    $item = audit06RefreshItem();
    $item->forceFill(['status' => 'unchanged'])->save();
    $runs = app(HubSpotRefreshRunService::class);

    expect($runs->reserveStaleItem($item->id, now()->subMinutes(20)))->toBeFalse()
        ->and($runs->markRunning($item->id, $item->company_id))->toBeFalse();
    app()->call([new RefreshCompanyFromHubSpot($item->company_id, $item->id), 'handle']);
    Http::assertNothingSent();
    expect($item->refresh()->status)->toBe('unchanged');
});

it('does not reserve or start an item from a closed run', function (): void {
    $item = audit06RefreshItem('running', 'completed');
    $runs = app(HubSpotRefreshRunService::class);

    expect($runs->reserveStaleItem($item->id, now()->subMinutes(20)))->toBeFalse()
        ->and($runs->markRunning($item->id, $item->company_id))->toBeFalse();
});

it('refreshes the timestamp of a running retry without resetting its original start', function (): void {
    $item = audit06RefreshItem();
    $runs = app(HubSpotRefreshRunService::class);
    expect($runs->markRunning($item->id, $item->company_id + 1))->toBeFalse()
        ->and($runs->markRunning($item->id, $item->company_id))->toBeTrue();
    $started = $item->refresh()->started_at;
    DB::table('hubspot_refresh_items')->where('id', $item->id)->update(['updated_at' => now()->subMinutes(30)]);
    expect($runs->markRunning($item->id, $item->company_id))->toBeTrue()
        ->and($item->refresh()->started_at->equalTo($started))->toBeTrue()
        ->and($item->updated_at)->toBeGreaterThan(now()->subMinute());
});

it('keeps bulk recovery outside the normal unique lock window', function (): void {
    Queue::fake();
    $item = audit06RefreshItem();
    DB::table('hubspot_refresh_items')->where('id', $item->id)->update(['updated_at' => now()->subMinutes(10)]);

    $this->artisan('hubspot:bulk-recover', ['--minutes' => 5])->assertSuccessful();
    Queue::assertNothingPushed();
});
