<?php

it('returns 413 for a body over the limit and saves nothing', function () {
    config(['app.debug' => false]);

    $this->postJson('/customers', ['name' => str_repeat('a', 70_000), 'email' => 'ada@example.test'])
        ->assertStatus(413)
        ->assertExactJson(['message' => 'The request body is too large.', 'code' => 'payload_too_large']);

    $this->assertDatabaseCount('customers', 0);
});

it('accepts a body of exactly the limit', function () {
    $requestBody = ['name' => 'Ada Obi', 'email' => 'ada@example.test'];
    config(['app.max_request_bytes' => strlen(json_encode($requestBody))]);

    $this->postJson('/customers', $requestBody)->assertCreated();
});
