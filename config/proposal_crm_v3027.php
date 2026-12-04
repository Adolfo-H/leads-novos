<?php

return [
    'enabled' => (bool) env('HUBSPOT_PROPOSAL_PUBLISH_ENABLED', true),
    'pipeline' => env('HUBSPOT_PROPOSAL_PIPELINE'),
    'stage' => env('HUBSPOT_PROPOSAL_STAGE'),
    'sent_stage' => env('HUBSPOT_PROPOSAL_SENT_STAGE'),
];
