<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function rd03Manager(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->forceFill(['commercial_role' => User::ROLE_MANAGER])->save();

    return $user;
}

beforeEach(function (): void {
    config()->set('campaign_mail.live_enabled', false);
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
});

it('exposes campaign operations and planned returns using the existing destinations', function (): void {
    $this->actingAs(rd03Manager())
        ->get(route('campaigns.index'))
        ->assertOk()
        ->assertSee('ec-prospector-campaigns.css', false)
        ->assertSeeInOrder(['Campanhas em curso', 'Próximas rodadas', 'Monitor de envios', 'Minhas campanhas', 'Próximas rodadas programadas'])
        ->assertSee('As datas são previsões, não garantias de entrega.');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('places queue attention and schedule ahead of the simulator without dispatching', function (): void {
    $this->actingAs(rd03Manager())
        ->get(route('campaigns.queue'))
        ->assertOk()
        ->assertSeeInOrder(['Exigem atenção', 'Aguardando', 'Precisa de atenção', 'Próximos envios', 'Quanto tempo vai levar?'])
        ->assertSee('Nenhum horário é garantido.')
        ->assertSee('Sem envio');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('keeps the reply categories and consolidated feed available', function (): void {
    $this->actingAs(rd03Manager())
        ->get(route('campaigns.replies'))
        ->assertOk()
        ->assertSee('data-ec-redesign="campaigns-replies"', false)
        ->assertSee('Comerciais')
        ->assertSee('Retornos úteis')
        ->assertSee('Respostas de teste')
        ->assertSee('Todas as respostas');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('explains global sending policy beside the unchanged settings submission', function (): void {
    $this->actingAs(rd03Manager())
        ->get(route('campaigns.settings'))
        ->assertOk()
        ->assertSeeInOrder(['Remetentes e caixas', 'Limites operacionais', 'Contas comerciais de envio', 'Configuração técnica do SMTP', 'Alcance da alteração', 'Salvar limites autorizados'])
        ->assertSee('wire:submit="saveSettings"', false)
        ->assertSee('Salvar não inicia, retoma ou aprova nenhuma campanha.');
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('explains eligibility before analysis without creating a draft', function (): void {
    $this->actingAs(rd03Manager())
        ->get(route('campaigns.prospecting.index'))
        ->assertOk()
        ->assertSeeInOrder(['Indicadores de elegibilidade', 'Proteções da seleção', 'Clientes conhecidos', '1. Encontrar empresas para prospectar', 'Analisar empresas e e-mails'], false)
        ->assertSee('name="analyze" value="1"', false)
        ->assertDontSee('id="ecpi80-draft"', false);
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});
