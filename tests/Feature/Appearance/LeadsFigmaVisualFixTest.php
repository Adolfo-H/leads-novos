<?php

it('preserves the scoped light Figma palette for Leads', function (): void {
    $css = file_get_contents(resource_path('css/leads-figma.css'));
    $app = file_get_contents(resource_path('css/app.css'));

    expect($css)->not->toBeFalse()
        ->toContain('body.ec-app-body:has(.leads-rf)')
        ->toContain('.ec-page-shell.leads-rf .lv13-lead-line')
        ->toContain('background: #fff !important;');

    expect($app)->not->toBeFalse()
        ->toContain("@import './leads-figma.css';");
});
