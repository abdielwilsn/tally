<?php

use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Deposits\DepositsServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Reconciliation\ReconciliationServiceProvider;
use App\Modules\Transfers\TransfersServiceProvider;
use App\Modules\Wallets\WalletsServiceProvider;
use App\Modules\Webhooks\WebhooksServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CustomersServiceProvider::class,
    WalletsServiceProvider::class,
    TransfersServiceProvider::class,
    WebhooksServiceProvider::class,
    DepositsServiceProvider::class,
    NotificationsServiceProvider::class,
    ReconciliationServiceProvider::class,
];
