<?php

return [
    // Credentials belong in .env, not in this file or Git.
    'google' => [
        'client_id' => env('AGENDA_GOOGLE_CLIENT_ID'),
        'client_secret' => env('AGENDA_GOOGLE_CLIENT_SECRET'),
    ],
    'microsoft' => [
        'client_id' => env('AGENDA_MICROSOFT_CLIENT_ID'),
        'client_secret' => env('AGENDA_MICROSOFT_CLIENT_SECRET'),
    ],
    'redirect_base' => env('AGENDA_REDIRECT_BASE'),
    'auto_sync' => (bool) env('AGENDA_AUTO_SYNC', false),
];
