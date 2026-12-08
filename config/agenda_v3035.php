<?php

return [
    // ICS is the only active integration. Calendar URLs are encrypted in the database.
    'auto_sync' => (bool) env('AGENDA_AUTO_SYNC', false),
];
