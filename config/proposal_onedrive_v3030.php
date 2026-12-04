<?php

return [
    'enabled' => (bool) env('PROPOSAL_ONEDRIVE_ENABLED', false),
    // The local Compose override mounts only the authorized Windows folder here.
    'root' => '/mnt/ec-proposals-onedrive',
];
