<?php

namespace App\Modules\Deposits;

use App\Modules\Deposits\Console\SignPaymentXWebhook;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class DepositsServiceProvider extends ServiceProvider
{
    /**
     * Register the module's routes and console commands.
     */
    public function boot(): void
    {
        Route::middleware('api')->group(__DIR__.'/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SignPaymentXWebhook::class]);
        }
    }
}
