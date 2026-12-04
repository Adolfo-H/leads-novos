<?php

return [
    'enabled' => (bool) env('HUBSPOT_PROPOSAL_PUBLISH_ENABLED', true),
    'pipeline' => env('HUBSPOT_PROPOSAL_PIPELINE'),
    'stage' => env('HUBSPOT_PROPOSAL_STAGE'),
    'sent_stage' => env('HUBSPOT_PROPOSAL_SENT_STAGE'),
    // EC_CRM_PDF_V3032: default off in PHPUnit; no upload when publication itself is disabled.
    'attach_pdf' => (bool) env('HUBSPOT_PROPOSAL_ATTACH_PDF', env('APP_ENV') !== 'testing'),
];
