<?php

describe('GET /api', function () {
    it('returns a hello world message', function () {
        $response = $this->getJson('/api');

        $response->assertOk()
            ->assertJsonPath('message', 'Hello World');
    });
});
