<?php

use Illuminate\Support\Facades\Artisan;

it('keeps the committed OpenAPI document in sync with the code', function () {
    $generatedPath = storage_path('framework/testing/openapi.json');

    Artisan::call('scramble:export', ['--path' => $generatedPath]);

    expect(json_decode((string) file_get_contents($generatedPath), true))
        ->toBe(json_decode((string) file_get_contents(base_path('docs/openapi.json')), true), 'docs/openapi.json is stale: run `php artisan scramble:export`.');
});

it('does not expose the API documentation outside the local environment', function (string $uri) {
    $this->get($uri)->assertForbidden();
})->with(['/docs/api', '/docs/api.json']);
