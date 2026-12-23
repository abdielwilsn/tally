<?php

use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Wallets\WalletsServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CustomersServiceProvider::class,
    WalletsServiceProvider::class,
];
