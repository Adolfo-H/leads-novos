<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\ProspectorPrivateHttpsServiceProvider;
use App\Providers\UserAccessV3038ServiceProvider;

return [
    AppServiceProvider::class,
    UserAccessV3038ServiceProvider::class,
    FortifyServiceProvider::class,
    ProspectorPrivateHttpsServiceProvider::class, // EC_A242_TRUSTED_PRIVATE_PROXY
];
