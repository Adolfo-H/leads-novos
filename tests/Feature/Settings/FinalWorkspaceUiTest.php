<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function finalWorkspaceManager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
});

it('renders profile data with the original profile controls', function () {
    $user = finalWorkspaceManager();

    $this->actingAs($user)
        ->get(route('profile.edit'))
        ->assertSuccessful()
        ->assertSee('ec-cfg-v63', false)
        ->assertSee('Informações pessoais')
        ->assertSee($user->name)
        ->assertSee('updateProfileInformation', false)
        ->assertDontSee('ec-settings-hero-visual', false);
});

it('preserves validation of invalid profile email', function () {
    $user = finalWorkspaceManager();
    $previousEmail = $user->email;

    Livewire::actingAs($user)
        ->test('pages::settings.profile')
        ->set('email', 'email-invalido')
        ->call('updateProfileInformation')
        ->assertHasErrors(['email']);

    expect($user->refresh()->email)->toBe($previousEmail);
});

it('renders the three appearance choices without altering account data', function () {
    $user = finalWorkspaceManager();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertSuccessful()
        ->assertSee('Claro')
        ->assertSee('Escuro')
        ->assertSee('Sistema')
        ->assertSee('x-model="theme"', false)
        ->assertSee('window.EcAppearanceV65.set($event.target.value)', false)
        ->assertDontSee('ec-settings-hero-visual', false);

    Http::assertNothingSent();
});
