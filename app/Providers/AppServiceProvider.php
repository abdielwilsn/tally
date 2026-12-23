<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->logFailedJobs();
    }

    /**
     * Say which background job failed. Laravel already logs the exception, but
     * not the job it came from. The ID matches the one in failed_jobs.
     */
    protected function logFailedJobs(): void
    {
        Queue::failing(function (JobFailed $event): void {
            Log::error('A background job failed.', [
                'job' => $event->job->resolveName(),
                'job_id' => $event->job->uuid(),
                'attempts' => $event->job->attempts(),
                'exception_class' => $event->exception::class,
            ]);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Outside production: fail loudly on lazy loading (hidden N+1 queries),
        // unfillable attributes and missing attributes instead of ignoring them.
        Model::shouldBeStrict(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
