<?php

use App\Models\User;
use App\Services\Agenda\TeamAgendaV3035;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['agenda_v3035.auto_sync' => false]);
});

function agendaActorV3035(): User
{
    return User::factory()->create(['email_verified_at' => now(), 'commercial_role' => User::ROLE_MANAGER]);
}

/** @return array{int,int} */
function agendaSourceV3035(User $user, string $sharing = 'busy', string $provider = 'ics'): array
{
    $a = (int) DB::table('ec_agenda_accounts')->insertGetId(['user_id' => $user->id, 'provider' => $provider, 'account_key' => hash('sha256', 'test-'.$user->id.'-'.$provider), 'label' => 'Conta privada', 'secret' => Crypt::encryptString('https://outlook.live.com/owa/calendar/test/opaque/calendar.ics'), 'created_at' => now(), 'updated_at' => now()]);
    $c = (int) DB::table('ec_agenda_calendars')->insertGetId(['account_id' => $a, 'remote_key' => hash('sha256', 'cal1'), 'remote_id' => 'cal1', 'name' => 'Agenda privada', 'sharing' => $sharing, 'timezone' => TeamAgendaV3035::ZONE, 'synced_at' => now('UTC'), 'created_at' => now(), 'updated_at' => now()]);

    return [$a, $c];
}

it('creates authorized internal users with the database default manager while public registration remains closed', function (): void {
    $user = User::query()->create(['name' => 'Novo perfil', 'email' => 'novo-v3035@example.test', 'password' => 'password123']);
    expect($user->refresh()->commercial_role)->toBe(User::ROLE_MANAGER);
    $this->get('/register')->assertNotFound();
    Http::assertNothingSent();
});

it('allows only authenticated verified managers and retires both OAuth endpoints', function (): void {
    $this->get(route('agenda.index'))->assertRedirect(route('login'));
    $unverified = User::factory()->unverified()->create();
    $this->actingAs($unverified)->get(route('agenda.index'))->assertRedirect();
    $user = agendaActorV3035();
    $this->actingAs($user)->get(route('agenda.index'))->assertOk()->assertSee('Agenda')->assertSee('Minhas conexões')->assertDontSee('Configuração das integrações');
    foreach (['google', 'microsoft'] as $provider) {
        $this->post('/agenda/conectar/'.$provider)->assertNotFound();
        $this->get('/agenda/conectar/'.$provider.'/retorno?code=fake&state=fake')->assertNotFound();
    }
    Http::assertNothingSent();
});

it('keeps private titles and personal calendars hidden and forbids managing another persons connection', function (): void {
    $owner = agendaActorV3035();
    $viewer = agendaActorV3035();
    [$account, $calendar] = agendaSourceV3035($owner);
    $now = CarbonImmutable::now('UTC');
    foreach ([['id' => 'a', 'title' => 'Título reservado', 'private' => false, 'busy' => true], ['id' => 'b', 'title' => 'Segredo privado', 'private' => true, 'busy' => true], ['id' => 'c', 'title' => 'Evento livre', 'private' => false, 'busy' => false]] as $event) {
        DB::table('ec_agenda_events')->insert(['calendar_id' => $calendar, 'remote_key' => hash('sha256', $event['id']), 'title' => $event['title'], 'starts_at' => $now->format('Y-m-d H:i:s'), 'ends_at' => $now->addHour()->format('Y-m-d H:i:s'), 'all_day' => false, 'private' => $event['private'], 'busy' => $event['busy']]);
    }
    $service = app(TeamAgendaV3035::class);
    $window = [$now->subHour(), $now->addHours(2)];
    expect(array_column($service->visible($viewer->id, ...$window), 'title'))->toBe(['Ocupado', 'Compromisso privado']);
    $this->actingAs($viewer)->post(route('agenda.sharing', $calendar), ['sharing' => 'details'])->assertNotFound();
    $this->post(route('agenda.disconnect', $account), ['confirm' => '1'])->assertNotFound();
    $this->post(route('agenda.sync', $account))->assertNotFound();
    $this->actingAs($owner)->post(route('agenda.sharing', $calendar), ['sharing' => 'details'])->assertRedirect();
    expect(array_column($service->visible($viewer->id, ...$window), 'title'))->toBe(['Título reservado', 'Compromisso privado']);
    $this->post(route('agenda.sharing', $calendar), ['sharing' => 'personal'])->assertRedirect();
    expect($service->visible($viewer->id, ...$window))->toBe([]);
    $this->post(route('agenda.disconnect', $account), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_events')->count())->toBe(0)->and(DB::table('ec_agenda_accounts')->count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves legacy OAuth records without syncing or displaying their events and allows owner disconnection', function (): void {
    $owner = agendaActorV3035();
    [$account, $calendar] = agendaSourceV3035($owner, 'details', 'microsoft');
    $now = CarbonImmutable::now('UTC');
    DB::table('ec_agenda_events')->insert(['calendar_id' => $calendar, 'remote_key' => hash('sha256', 'legacy'), 'title' => 'Legacy hidden', 'starts_at' => $now->format('Y-m-d H:i:s'), 'ends_at' => $now->addHour()->format('Y-m-d H:i:s'), 'all_day' => false, 'private' => false, 'busy' => true]);
    expect(app(TeamAgendaV3035::class)->visible($owner->id, $now->subHour(), $now->addHours(2)))->toBe([]);
    $this->actingAs($owner)->post(route('agenda.sync', $account))->assertNotFound();
    config(['agenda_v3035.auto_sync' => true]);
    $this->artisan('agenda:sincronizar')->assertSuccessful();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(1);
    $this->post(route('agenda.disconnect', $account), ['confirm' => '1'])->assertRedirect();
    expect(DB::table('ec_agenda_accounts')->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not contact providers when the scheduled refresh has not been enabled', function (): void {
    $this->artisan('agenda:sincronizar')->assertSuccessful();
    Http::assertNothingSent();
});
