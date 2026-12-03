<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('preserves the global search Enter hint on the remaining routes', function (): void {
    $sidebar = file_get_contents(resource_path('views/layouts/app/sidebar.blade.php'));
    $search = file_get_contents(resource_path('views/components/global-company-search.blade.php'));

    expect($sidebar)->toContain("'leads.index', 'companies.show'")
        ->and($search)->toContain("@unless (request()->routeIs('prospecting.*', 'contacts.whatsapp'))")
        ->toContain('<kbd aria-hidden="true">Enter</kbd>');
});
