<?php

use Illuminate\Support\Facades\DB;

it('returns 500 with only a code and the correlation ID when something unexpected fails', function () {
    config(['app.debug' => false]);
    DB::statement('ALTER TABLE customers RENAME COLUMN name TO full_name');

    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test'], ['X-Correlation-ID' => 'req-500']);

    $response->assertInternalServerError()
        ->assertHeader('X-Correlation-ID', 'req-500')
        ->assertExactJson(['message' => 'Server Error', 'code' => 'server_error', 'correlationId' => 'req-500']);
});

it('adds a code to a 422 validation error and keeps the field errors', function () {
    $this->postJson('/customers', ['name' => 'Ada Obi'])
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The email field is required.',
            'errors' => ['email' => ['The email field is required.']],
            'code' => 'validation_failed',
        ]);
});

it('returns 405 with a code for an unsupported method', function () {
    config(['app.debug' => false]);

    $this->deleteJson('/transfers')->assertMethodNotAllowed()->assertJsonPath('code', 'method_not_allowed');
});

it('keeps the code a business refusal already has', function () {
    $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test'])->assertCreated();

    $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test'])
        ->assertConflict()
        ->assertExactJson(['message' => 'A customer with this email address already exists.', 'code' => 'customer_email_taken']);
});
