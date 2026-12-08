<?php

use App\Models\HubSpotContact;
use App\Models\User;
use App\Services\Contacts\ContactPeopleDirectory;
use App\Services\Contacts\ContactWhatsappStatusBridge;
use App\Services\Contacts\WhatsappPhoneRegistry;
use Illuminate\Support\Facades\DB;

function audit04Manager(): User
{
    $manager = User::factory()->create(['email_verified_at' => now()]);
    $manager->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $manager;
}

it('promotes an existing technical positive only after an explicit human confirmation', function (): void {
    $manager = audit04Manager();
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-1', 'first_name' => 'Contato confirmado', 'phone' => '45 99999-1010',
    ]);
    $registry = app(WhatsappPhoneRegistry::class);
    $registry->sync();
    $id = (int) DB::table('whatsapp_phone_numbers')->where('phone_key', '5545999991010')->value('id');
    expect($id)->toBeGreaterThan(0);
    DB::table('whatsapp_phone_numbers')->where('id', $id)->update([
        'status' => 'yes', 'evidence' => 'web_found_unofficial', 'verified_by' => null, 'verified_at' => now('UTC'),
    ]);
    $bridge = app(ContactWhatsappStatusBridge::class);
    $bridge->change($manager, 'hubspot:audit04-1', '45999991010', 'phone', 'yes');
    $record = DB::table('whatsapp_phone_numbers')->where('id', $id)->first();
    expect($record->evidence)->toBe('directory_manual_check')
        ->and((int) $record->verified_by)->toBe($manager->id)
        ->and($registry->totals()['pending'])->toBe(0);
    $event = DB::table('whatsapp_phone_events')->where('phone_id', $id)->first();
    expect($event->old_status)->toBe('yes')->and($event->new_status)->toBe('yes')
        ->and($event->evidence)->toBe('directory_manual_check')
        ->and((int) $event->actor_id)->toBe($manager->id);
    $bridge->change($manager, 'hubspot:audit04-1', '45999991010', 'phone', 'yes');
    expect(DB::table('whatsapp_phone_events')->where('phone_id', $id)->count())->toBe(1);

    // A nova ocorrência deve herdar a confirmação humana durante a indexação local.
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-2', 'first_name' => 'Contato novo', 'phone' => '+55 45 99999-1010',
    ]);
    $registry->sync();
    expect(DB::table('contact_phone_verifications')->where('source_key', 'hubspot:audit04-2')->value('whatsapp_status'))->toBe('yes')
        ->and((int) DB::table('contact_phone_verifications')->where('source_key', 'hubspot:audit04-2')->value('verified_by'))->toBe($manager->id);
});

it('keeps distinct contact and occurrence counters correct after an origin number changes', function (): void {
    $manager = audit04Manager();
    $contact = HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-3', 'first_name' => 'Telefone duplo',
        'phone' => '45 99999-2020', 'mobile_phone' => '45 99999-2020',
    ]);
    app(WhatsappPhoneRegistry::class)->sync();
    $oldId = (int) DB::table('whatsapp_phone_numbers')->where('phone_key', '5545999992020')->value('id');
    $contact->update(['phone' => '45 99999-3030']);
    DB::enableQueryLog();
    try {
        app(ContactWhatsappStatusBridge::class)->change($manager, 'hubspot:audit04-3', '45999993030', 'phone', 'yes');
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $old = DB::table('whatsapp_phone_numbers')->where('id', $oldId)->first();
    $new = DB::table('whatsapp_phone_numbers')->where('phone_key', '5545999993030')->first();
    expect((int) $old->contacts_count)->toBe(1)->and((int) $old->occurrences_count)->toBe(1)
        ->and((int) $new->contacts_count)->toBe(1)->and((int) $new->occurrences_count)->toBe(1);
    $aggregates = collect($queries)->filter(static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(distinct source_key)'));
    expect($aggregates)->toHaveCount(2);
    foreach ($aggregates as $query) {
        expect(strtolower($query['query']))->toContain('count(*) as occurrences_count');
    }
});

it('finds national and international representations without changing the source numbers', function (): void {
    $national = HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-4', 'first_name' => 'Nacional', 'phone' => '(45) 98888-1212',
    ]);
    $international = HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-5', 'first_name' => 'Internacional', 'phone' => '+55 (45) 98888-1212',
    ]);
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-6', 'first_name' => 'Outro', 'phone' => '+55 (45) 98888-1213',
    ]);
    $directory = app(ContactPeopleDirectory::class);
    foreach (['45988881212', '5545988881212'] as $search) {
        $page = $directory->paginate(search: $search);
        expect($page->total())->toBe(2)
            ->and(collect($page->items())->pluck('source_key')->sort()->values()->all())
            ->toBe(['hubspot:audit04-4', 'hubspot:audit04-5']);
    }
    expect($national->refresh()->phone)->toBe('(45) 98888-1212')
        ->and($international->refresh()->phone)->toBe('+55 (45) 98888-1212');
});

it('keeps phone presence, confirmed status and counters consistent for whitespace and punctuation', function (): void {
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-7', 'first_name' => 'Telefone com espacos', 'phone' => "+55\t(45)\u{00A0}99999-4040",
    ]);
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-8', 'first_name' => 'Sem telefone', 'phone' => " - /\t\r\n",
    ]);
    DB::table('contact_phone_verifications')->insert([
        'source_key' => 'hubspot:audit04-7', 'phone_normalized' => '5545999994040', 'whatsapp_status' => 'yes',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $directory = app(ContactPeopleDirectory::class);
    $page = $directory->paginate(segment: 'with_phone');
    expect($page->total())->toBe(1)->and($page->items()[0]->whatsapp_status)->toBe('yes')
        ->and($directory->paginate(whatsapp: 'yes')->total())->toBe(1)
        ->and($directory->paginate(whatsapp: 'unknown')->total())->toBe(0)
        ->and($directory->totalsLean())->toBe($directory->totalsAggregated())
        ->and($directory->totalsLean()['wa_yes'])->toBe(1)
        ->and($directory->totalsLean()['wa_unknown'])->toBe(0);
});

it('keeps repeated technical events separate from a human confirmation', function (): void {
    HubSpotContact::query()->create([
        'hubspot_id' => 'audit04-9', 'first_name' => 'Contato técnico',
        'phone' => '45 99999-5050', 'mobile_phone' => '45 99999-5050',
    ]);
    app(WhatsappPhoneRegistry::class)->sync();
    $id = (int) DB::table('whatsapp_phone_numbers')->where('phone_key', '5545999995050')->value('id');
    $checkedAt = now('UTC')->subMinute();
    DB::table('whatsapp_phone_numbers')->where('id', $id)->update([
        'status' => 'yes', 'evidence' => 'web_found_unofficial', 'verified_at' => $checkedAt, 'verified_by' => null,
    ]);
    DB::table('contact_phone_verifications')->insert([
        'source_key' => 'hubspot:audit04-9', 'phone_normalized' => '45999995050', 'whatsapp_status' => 'yes',
        'verified_at' => $checkedAt, 'verified_by' => null, 'created_at' => $checkedAt, 'updated_at' => $checkedAt,
    ]);
    DB::table('whatsapp_web_probe_events')->insert(array_fill(0, 5, [
        'phone_id' => $id, 'result' => 'found', 'checked_at' => $checkedAt,
    ]));
    $directory = app(ContactPeopleDirectory::class);
    $page = $directory->paginate(whatsapp: 'identified');
    expect($page->total())->toBe(1)->and($page->items()[0]->whatsapp_status)->toBe('unknown')
        ->and($page->items()[0]->whatsapp_robot_identified)->toBeTrue()
        ->and($directory->paginate(whatsapp: 'yes')->total())->toBe(0)
        ->and($directory->totalsLean()['wa_yes'])->toBe(0);
});
