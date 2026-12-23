<?php

use App\Providers\AppServiceProvider;
use Modules\Customers\CustomersServiceProvider;
use Modules\Deposits\DepositsServiceProvider;
use Modules\Health\HealthServiceProvider;
use Modules\Notifications\NotificationsServiceProvider;
use Modules\Reconciliation\ReconciliationServiceProvider;
use Modules\Transfers\TransfersServiceProvider;
use Modules\Wallets\WalletsServiceProvider;
use Modules\Webhooks\WebhooksServiceProvider;

return [
    AppServiceProvider::class,
    CustomersServiceProvider::class,
    WalletsServiceProvider::class,
    TransfersServiceProvider::class,
    WebhooksServiceProvider::class,
    DepositsServiceProvider::class,
    NotificationsServiceProvider::class,
    ReconciliationServiceProvider::class,
    HealthServiceProvider::class,
];
