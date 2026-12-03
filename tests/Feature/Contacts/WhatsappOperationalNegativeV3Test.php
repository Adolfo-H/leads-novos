<?php

use App\Models\User;
use App\Services\Contacts\WhatsappPhoneRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

it('groups inconclusive and not found as operational negatives without rewriting the technical evidence', function (): void {
    Mail::fake();
    Queue::fake();
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();
    $fixtures = [
        ['5545999917011', 'unknown', null, 'inconclusive'],
        ['5545999917012', 'unknown', null, 'not_found'],
        ['5545999917013', 'unknown', null, 'error'],
        ['5545999917014', 'unknown', null, null],
        ['5545999917015', 'yes', 'manual_app_confirmed', 'inconclusive'],
        ['5545999917016', 'no', 'manual_app_unavailable', 'found'],
    ];
    foreach ($fixtures as [$digits, $status, $evidence, $result]) {
        $id = (int) DB::table('whatsapp_phone_numbers')->insertGetId([
            'phone_key' => 'br:'.$digits, 'digits' => $digits, 'e164' => $digits,
            'kind' => 'mobile', 'status' => $status, 'evidence' => $evidence,
            'contacts_count' => 1, 'occurrences_count' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($result !== null) {
            DB::table('whatsapp_web_probe_results')->insert([
                'phone_id' => $id, 'result' => $result, 'provider' => 'baileys_unofficial', 'checked_at' => now(),
                'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
    $registry = app(WhatsappPhoneRegistry::class);
    expect($registry->totals())->toMatchArray(['total' => 6, 'yes' => 1, 'no' => 3, 'pending' => 2]);
    expect($registry->search('', 'all', 'no', 'all', 1)->total())->toBe(3)
        ->and($registry->search('', 'all', 'unknown', 'all', 1)->total())->toBe(2)
        ->and($registry->search('', 'all', 'yes', 'all', 1)->total())->toBe(1);
    $this->actingAs($actor)->get(route('contacts.whatsapp', ['busca' => '5545999917011']))->assertOk()
        ->assertSee('Não tem WhatsApp · triagem operacional')->assertSee('sem comprovação de ausência');
    $this->get(route('contacts.whatsapp', ['busca' => '5545999917013']))->assertOk()->assertSee('Falha na consulta');
    expect(DB::table('whatsapp_phone_numbers')->where('e164', '5545999917011')->value('status'))->toBe('unknown')
        ->and(DB::table('whatsapp_web_probe_results')->where('result', 'inconclusive')->count())->toBe(2)
        ->and(DB::table('contact_phone_verifications')->count())->toBe(0);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});
