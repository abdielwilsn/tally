<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Modules\Customers\Models\Customer;

it('creates a customer and returns 201', function () {
    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test']);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Ada Obi')
        ->assertJsonPath('data.email', 'ada@example.test');
    expect($response->json('data.id'))->toBeUuid();
    $this->assertDatabaseHas('customers', ['id' => $response->json('data.id'), 'email' => 'ada@example.test']);
});

it('stores the email in lower case', function () {
    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'Ada.Obi@Example.TEST']);

    $response->assertCreated()->assertJsonPath('data.email', 'ada.obi@example.test');
});

it('returns 409 when the email is already registered in any letter case', function () {
    Customer::factory()->create(['email' => 'ada@example.test']);

    $response = $this->postJson('/customers', ['name' => 'Another Ada', 'email' => 'ADA@example.test']);

    $response->assertConflict()->assertExactJson([
        'message' => 'A customer with this email address already exists.',
        'code' => 'customer_email_taken',
    ]);
    $this->assertDatabaseCount('customers', 1);
});

it('does not blame the email when a different unique index refuses the customer', function () {
    Exceptions::fake();
    DB::statement('CREATE UNIQUE INDEX customers_name_unique ON customers (name)');
    Customer::factory()->create(['name' => 'Ada Obi', 'email' => 'ada@example.test']);

    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'other@example.test']);

    $response->assertInternalServerError()->assertJsonPath('code', 'server_error');
    Exceptions::assertReported(fn (UniqueConstraintViolationException $exception): bool => $exception->index === 'customers_name_unique');
    $this->assertDatabaseCount('customers', 1);
});

it('returns 422 when name and email are missing', function () {
    $response = $this->postJson('/customers', []);

    $response->assertUnprocessable()->assertJsonValidationErrors([
        'name' => 'The name field is required.',
        'email' => 'The email field is required.',
    ]);
    $this->assertDatabaseCount('customers', 0);
});

it('returns 422 for an invalid email address', function (string $email, string $message) {
    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => $email]);

    $response->assertUnprocessable()->assertJsonValidationErrors(['email' => $message]);
})->with([
    'not an email' => ['ada-at-example', 'The email field must be a valid email address.'],
    'too long' => [str_repeat('a', 310).'@example.test', 'The email field must not be greater than 320 characters.'],
]);

it('returns 422 when the name is longer than 200 characters', function () {
    $response = $this->postJson('/customers', ['name' => str_repeat('a', 201), 'email' => 'ada@example.test']);

    $response->assertUnprocessable()->assertJsonValidationErrors([
        'name' => 'The name field must not be greater than 200 characters.',
    ]);
});

it('returns 422 for text the database would cut short or cannot store', function (array $changedFields, string $field, string $message) {
    $response = $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test', ...$changedFields]);

    $response->assertUnprocessable()->assertOnlyJsonValidationErrors([$field => $message]);
    $this->assertDatabaseCount('customers', 0);
})->with([
    'NUL in the name' => [['name' => "Ada\0Obi"], 'name', 'The name may not contain control characters.'],
    'line break in the name' => [['name' => "Ada\nObi"], 'name', 'The name may not contain control characters.'],
    'NUL in the email' => [['email' => "ada\0b@example.test"], 'email', 'The email may not contain control characters.'],
]);

it('returns 422 for a name that is not valid UTF-8', function () {
    $response = $this->post('/customers', ['name' => "\xff\xfe", 'email' => 'ada@example.test']);

    $response->assertUnprocessable()->assertOnlyJsonValidationErrors('name');
});

it('accepts names in any script', function (string $name) {
    $this->postJson('/customers', ['name' => $name, 'email' => 'ada@example.test'])->assertCreated()->assertJsonPath('data.name', $name);
})->with(['Adébáyọ̀ Ọlá', "Chimamanda N'Dour-Smith", '山田太郎']);
