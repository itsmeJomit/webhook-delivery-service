<?php

test('GET /api returns hello world', function () {
    $this->getJson('/api')
        ->assertOk()
        ->assertJson(['message' => 'Hello World']);
});
