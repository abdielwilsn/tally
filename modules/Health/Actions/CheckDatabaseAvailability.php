<?php

namespace Modules\Health\Actions;

use Illuminate\Support\Facades\DB;
use Throwable;

class CheckDatabaseAvailability
{
    /**
     * Whether PostgreSQL answers a query right now. The reason for a failure
     * goes to the logs, never to the caller.
     */
    public function handle(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
