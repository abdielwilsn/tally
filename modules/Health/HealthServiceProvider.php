<?php

namespace Modules\Health;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class HealthServiceProvider extends ServiceProvider
{
    /**
     * Register the module's routes.
     */
    public function boot(): void
    {
        Route::middleware('api')->group(__DIR__.'/routes.php');
    }
}
