<?php

use App\Models\EcProposal;

it('nao acrescenta aviso aos aceites automaticos na listagem', function (string $status): void {
    $proposal = new EcProposal;
    $proposal->forceFill(['status' => $status]);
    $html = view('proposals.individual-row-v3018', [
        'individualRow3018' => $proposal,
        'individualEffective3018' => 'accepted',
    ])->render();

    expect(trim($html))->toBe('');
})->with(['imported', 'issued', 'sent', 'accepted']);

it('exibe somente decisoes individuais ativas sem mudar a categoria sem negocio', function (string $state, bool $visible): void {
    $proposal = new EcProposal;
    $proposal->forceFill(['status' => 'imported', 'individual_decision_v3018' => 'declined']);
    $html = view('proposals.individual-row-v3018', [
        'individualRow3018' => $proposal,
        'individualEffective3018' => $state,
    ])->render();

    expect(str_contains($html, 'Decisão individual'))->toBe($visible)
        ->and($html)->not->toContain('Pelo negócio · conferir');
})->with([['declined', true], ['no_hubspot', false]]);
