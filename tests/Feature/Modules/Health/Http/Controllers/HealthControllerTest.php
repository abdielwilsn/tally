<?php

use Illuminate\Support\Facades\Exceptions;

it('returns 200 when the application and database are available', function () {
    $this->getJson('/health')->assertOk()->assertExactJson([
        'status' => 'ok',
        'checks' => ['application' => 'ok', 'database' => 'ok'],
    ]);
});

it('returns 503 without saying why, and reports the cause, when the database is unreachable', function () {
    Exceptions::fake();
    // Nothing listens on port 1, so this is a real refused connection.
    config(['database.connections.unreachable' => [...config('database.connections.pgsql'), 'port' => 1], 'database.default' => 'unreachable']);

    $response = $this->getJson('/health');

    config(['database.default' => 'pgsql']);
    $response->assertServiceUnavailable()->assertExactJson([
        'status' => 'unavailable',
        'checks' => ['application' => 'ok', 'database' => 'unavailable'],
    ]);
    Exceptions::assertReportedCount(1);
});
