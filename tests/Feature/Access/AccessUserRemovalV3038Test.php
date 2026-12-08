<?php

use App\Models\AccountAccessRequest;
use App\Models\Company;
use App\Models\User;
use App\Services\Agenda\PublishedCalendarV3036;
use App\Services\CommercialRoleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Mail::fake();
    config(['access_requests.approver_email' => 'admin-v3038@example.test', 'agenda_v3035.auto_sync' => false]);
});

function accessApproverV3038(): User
{
    return User::factory()->create(['name' => 'Administrador V3038', 'email' => 'admin-v3038@example.test', 'commercial_role' => User::ROLE_MANAGER]);
}

function accessMemberV3038(): User
{
    return User::factory()->create(['name' => 'Conta duplicada V3038', 'email' => 'duplicada-v3038@example.test', 'remember_token' => 'remember-v3038']);
}

/** @return array{confirm_email:string,confirm_remove:string} */
function removalDataV3038(User $user): array
{
    return ['confirm_email' => $user->email, 'confirm_remove' => '1'];
}

it('shows account management only to the original approver and identifies the protected account', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    $this->get(route('access.requests.index'))->assertRedirect(route('login'));
    $this->actingAs($member)->get(route('access.requests.index'))->assertForbidden();
    $this->post(route('access.users.remove-v3038', $admin), removalDataV3038($admin))->assertForbidden();
    $this->actingAs($admin)->get(route('access.requests.index', ['contas' => 'ativas']))->assertOk()->assertSee('Usuários')->assertSee($member->email)->assertSee('Administrador protegido')->assertSee(route('access.users.remove-v3038', $member), false)->assertDontSee(route('access.users.remove-v3038', $admin), false);
    expect($member->refresh()->commercial_role)->toBe(User::ROLE_MANAGER);
    Http::assertNothingSent();
});

it('requires explicit confirmation of the exact email and cannot remove the approver', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    $this->actingAs($admin)->post(route('access.users.remove-v3038', $member))->assertSessionHasErrors(['confirm_email', 'confirm_remove']);
    $this->post(route('access.users.remove-v3038', $member), removalDataV3038($admin))->assertSessionHasErrors('confirm_email');
    $this->post(route('access.users.remove-v3038', $admin), removalDataV3038($admin))->assertForbidden();
    expect($member->refresh()->commercial_role)->toBe(User::ROLE_MANAGER)->and($admin->refresh()->commercial_role)->toBe(User::ROLE_MANAGER);
});

it('removes only the selected access and calendar credentials while preserving the commercial history', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    $request = AccountAccessRequest::query()->create(['name' => $member->name, 'email' => $member->email, 'company' => 'Teste', 'status' => 'activated', 'consent_at' => now(), 'activated_at' => now()]);
    $company = Company::query()->create(['cnpj_root' => '71828394', 'corporate_name' => 'Histórico V3038']);
    $assignment = $company->leadWorkState()->create(['assigned_user_id' => $member->id, 'status' => 'new']);
    $account = (int) DB::table('ec_agenda_accounts')->insertGetId(['user_id' => $member->id, 'provider' => 'ics', 'account_key' => hash('sha256', 'removed'), 'label' => 'Agenda removida', 'secret' => Crypt::encryptString('fixture'), 'created_at' => now(), 'updated_at' => now()]);
    $calendar = (int) DB::table('ec_agenda_calendars')->insertGetId(['account_id' => $account, 'remote_key' => hash('sha256', 'fixture'), 'remote_id' => 'fixture', 'name' => 'Agenda removida', 'sharing' => 'details', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('ec_agenda_events')->insert(['calendar_id' => $calendar, 'remote_key' => hash('sha256', 'event'), 'title' => 'Evento antigo', 'starts_at' => now(), 'ends_at' => now()->addHour(), 'all_day' => false, 'private' => false, 'busy' => true]);
    $otherAccount = DB::table('ec_agenda_accounts')->insertGetId(['user_id' => $admin->id, 'provider' => 'ics', 'account_key' => hash('sha256', 'kept'), 'label' => 'Agenda mantida', 'secret' => Crypt::encryptString('fixture-admin'), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('sessions')->insert(['id' => 'session-v3038', 'user_id' => $member->id, 'payload' => 'fixture', 'last_activity' => time()]);
    DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'fixture', 'created_at' => now()]);
    DB::table('passkeys')->insert(['user_id' => $member->id, 'name' => 'fixture', 'credential_id' => 'fixture-v3038', 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($admin)->get(route('agenda.index'))->assertOk()->assertSee($member->name);
    $this->post(route('access.users.remove-v3038', $member), removalDataV3038($member))->assertRedirect(route('access.requests.index'))->assertSessionHas('access_success');
    $this->assertDatabaseHas('users', ['id' => $member->id, 'email' => $member->email, 'name' => $member->name, 'commercial_role' => User::ROLE_REMOVED, 'email_verified_at' => null, 'remember_token' => null]);
    expect(Hash::check('password', $member->refresh()->password))->toBeFalse();
    expect($request->refresh()->status)->toBe('activated')->and((int) $assignment->refresh()->assigned_user_id)->toBe($member->id);
    $this->assertDatabaseMissing('ec_agenda_accounts', ['id' => $account]);
    $this->assertDatabaseMissing('ec_agenda_calendars', ['id' => $calendar]);
    $this->assertDatabaseMissing('ec_agenda_events', ['calendar_id' => $calendar]);
    $this->assertDatabaseHas('ec_agenda_accounts', ['id' => $otherAccount, 'user_id' => $admin->id]);
    $this->assertDatabaseMissing('sessions', ['id' => 'session-v3038']);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);
    $this->assertDatabaseMissing('passkeys', ['user_id' => $member->id]);
    $this->get(route('agenda.index'))->assertOk()->assertDontSee($member->name);
    $this->get(route('access.requests.index'))->assertOk()->assertSee('Acesso removido')->assertSee($member->email);
    $this->get(route('access.requests.index', ['contas' => 'removidas']))->assertOk()->assertSee('Acesso removido')->assertSee($member->email)->assertDontSee('data-access-account-v3038c="'.$admin->id.'"', false);
    $this->post(route('access.users.remove-v3038', $member), removalDataV3038($member))->assertRedirect()->assertSessionHas('access_success');
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

it('excludes removed accounts from the authentication provider, remember cookies, reset broker and direct authenticated requests', function (): void {
    $member = accessMemberV3038();
    // Simulate a historical removed row even if its old password or cookie survived.
    $member->forceFill(['commercial_role' => User::ROLE_REMOVED])->save();
    $provider = Auth::createUserProvider('users');
    expect($provider->retrieveById($member->id))->toBeNull()
        ->and($provider->retrieveByToken($member->id, 'remember-v3038'))->toBeNull()
        ->and($provider->retrieveByCredentials(['email' => $member->email, 'password' => 'password']))->toBeNull();
    expect(Password::sendResetLink(['email' => $member->email]))->toBe(Password::InvalidUser);
    $this->post(route('login.store'), ['email' => $member->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->actingAs($member)->get(route('dashboard'))->assertForbidden();
    $this->assertGuest();
    Mail::assertNothingSent();
});

it('does not allow the old role service or an in-flight ICS connect to revive a removed account', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    // Verified flag intentionally left set to prove the explicit archived-role guard works.
    $member->forceFill(['commercial_role' => User::ROLE_REMOVED])->save();
    expect(fn () => app(CommercialRoleService::class)->changeRole($admin, $member, User::ROLE_MANAGER))->toThrow(DomainException::class);
    expect(fn () => app(PublishedCalendarV3036::class)->connect($member->id, 'Teste', 'https://outlook.live.com/owa/calendar/example/fixture/calendar.ics'))->toThrow(RuntimeException::class);
    expect(DB::table('ec_agenda_accounts')->where('user_id', $member->id)->count())->toBe(0);
    Http::assertNothingSent();
});

it('waits for an active calendar synchronization before removing the account', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    $lock = Cache::lock('ec-agenda-user:'.$member->id, 1800);
    expect($lock->get())->toBeTrue();
    try {
        $this->actingAs($admin)->post(route('access.users.remove-v3038', $member), removalDataV3038($member))->assertRedirect()->assertSessionHas('access_error');
        expect($member->refresh()->commercial_role)->toBe(User::ROLE_MANAGER);
    } finally {
        $lock->release();
    }
});

it('renders only the original request table with removal in the action menu and account filters', function (): void {
    $admin = accessApproverV3038();
    $member = accessMemberV3038();
    $other = User::factory()->create(['name' => 'Conta sem convite', 'email' => 'sem-convite-v3038c@example.test']);
    $removed = User::factory()->create(['name' => 'Conta arquivada', 'email' => 'removida-v3038c@example.test', 'commercial_role' => User::ROLE_REMOVED]);
    AccountAccessRequest::query()->create(['name' => $member->name, 'email' => $member->email, 'company' => 'Empresa V3038c', 'status' => 'activated', 'consent_at' => now(), 'activated_at' => now()]);
    AccountAccessRequest::query()->create(['name' => 'Solicitante ainda sem conta', 'email' => 'pendente-v3038c@example.test', 'company' => 'Empresa V3038c', 'status' => 'pending', 'consent_at' => now()]);

    $response = $this->actingAs($admin)->get(route('access.requests.index'))->assertOk()
        ->assertSee('Aprovar solicitação')->assertSee('Remover acesso')->assertSee(route('access.users.remove-v3038', $member), false)
        ->assertDontSee(route('access.users.remove-v3038', $other), false)->assertDontSee(route('access.users.remove-v3038', $admin), false)
        ->assertDontSee('data-access-users-v3038', false);
    expect(substr_count((string) $response->getContent(), 'class="ec-access-v60__table"'))->toBe(1)
        ->and(substr_count((string) $response->getContent(), 'data-remove-url="'.route('access.users.remove-v3038', $member).'"'))->toBe(1);
    $this->get(route('access.requests.index', ['contas' => 'ativas', 'q' => 'sem-convite-v3038c']))->assertOk()
        ->assertSee($other->email)->assertSee(route('access.users.remove-v3038', $other), false)->assertDontSee($member->email);
    $this->get(route('access.requests.index', ['contas' => 'removidas']))->assertOk()->assertSee($removed->email)
        ->assertDontSee(route('access.users.remove-v3038', $removed), false)->assertDontSee($member->email);
    $this->get(route('access.requests.index', ['status' => 'pending']))->assertOk()->assertSee('Solicitante ainda sem conta')->assertDontSee(route('access.users.remove-v3038', $member), false);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});
