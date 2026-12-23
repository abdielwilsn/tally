<?php

test('the api root responds with json', function () {
    $this->getJson('/')->assertOk()->assertJson(['status' => 'ok']);
});
