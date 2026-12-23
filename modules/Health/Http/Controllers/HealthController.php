<?php

namespace Modules\Health\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Health\Actions\CheckDatabaseAvailability;

class HealthController extends Controller
{
    /**
     * Report whether the application and its database can serve requests.
     *
     * Returns `503` when the database is unavailable, so a load balancer stops
     * sending traffic here. `/up` only says that the process is running.
     */
    public function show(CheckDatabaseAvailability $checkDatabaseAvailability): JsonResponse
    {
        $isDatabaseAvailable = $checkDatabaseAvailability->handle();

        return response()->json([
            'status' => $isDatabaseAvailable ? 'ok' : 'unavailable',
            'checks' => [
                'application' => 'ok',
                'database' => $isDatabaseAvailable ? 'ok' : 'unavailable',
            ],
        ], $isDatabaseAvailable ? 200 : 503);
    }
}
