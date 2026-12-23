<?php

namespace App\Modules\Deposits;

use App\Modules\Deposits\Actions\CreditPaymentXDeposit;
use App\Modules\Webhooks\Handling\PaymentXEventHandler;
use Illuminate\Support\ServiceProvider;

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
