<?php

return [
    'enabled' => (bool) env('AGENDA_MS_ENABLED', false),
    'tenant_id' => env('AGENDA_MS_TENANT_ID', ''),
    'client_id' => env('AGENDA_MS_CLIENT_ID', ''),
    'client_secret' => env('AGENDA_MS_CLIENT_SECRET', ''),
    'redirect_uri' => env('AGENDA_MS_REDIRECT_URI', ''),
    'personal_local_email' => env('AGENDA_MS_PERSONAL_LOCAL_EMAIL', ''),
    'personal_microsoft_email' => env('AGENDA_MS_PERSONAL_MICROSOFT_EMAIL', ''),
];
