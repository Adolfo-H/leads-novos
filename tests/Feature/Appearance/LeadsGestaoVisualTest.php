<?php

it('preserves the functional lead page while applying the scoped contrast layer', function (): void {
    $style = file_get_contents(resource_path('css/app.css'));
    $leads = file_get_contents(resource_path('views/pages/leads/⚡index.blade.php'));

    expect($style)->not->toBeFalse()
        ->toContain('EC_LEADS_V35_BEGIN')
        ->toContain('EC_LEADS_V35_END')
        ->toContain('.leads-rf .rf-list-panel');

    expect($leads)->not->toBeFalse()
        ->toContain('leads-rf')
        ->toContain('wire:click')
        ->toContain('HubSpot');
});
