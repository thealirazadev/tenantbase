<?php

use App\Providers\AppServiceProvider;
use TenantBase\Tenancy\TenancyServiceProvider;
use TenantBase\Tenancy\View\SharedViewDataServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    SharedViewDataServiceProvider::class,
];
