<?php

namespace Modules\Deposits;

use Illuminate\Support\ServiceProvider;
use Modules\Deposits\Actions\CreditPaymentXDeposit;
use Modules\Webhooks\Handling\PaymentXEventHandler;

class DepositsServiceProvider extends ServiceProvider
{
    /**
     * Tell the Webhooks module which action handles PaymentX deposits.
     *
     * Without this tag, deposit events would be recorded as ignored and
     * never credited.
     */
    public function register(): void
    {
        $this->app->tag(CreditPaymentXDeposit::class, PaymentXEventHandler::class);
    }
}
