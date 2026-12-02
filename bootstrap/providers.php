<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\InstitutaMcpOAuthServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    InstitutaMcpOAuthServiceProvider::class,
];
