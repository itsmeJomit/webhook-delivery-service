<?php

use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

test('POST /api/subscribers creates a subscriber', function () {
    $response = $this->postJson('/api/subscribers', [
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/webhook',
        'secret' => 'super-secret',
    ]);

    $response->assertCreated()
        ->assertJson([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
        ])
        ->assertJsonMissing(['secret']);

    $this->assertDatabaseHas('subscribers', [
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/webhook',
    ]);
});

test('POST /api/subscribers encrypts secret in database', function () {
    $this->postJson('/api/subscribers', [
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/webhook',
        'secret' => 'super-secret',
    ]);

    $rawSecret = DB::table('subscribers')->value('secret');

    expect($rawSecret)->not->toBe('super-secret');
});

test('POST /api/subscribers validates required fields', function () {
    $this->postJson('/api/subscribers', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['creator_id', 'url', 'secret']);
});

test('POST /api/subscribers validates url format', function () {
    $this->postJson('/api/subscribers', [
        'creator_id' => 'creator-1',
        'url' => 'not-a-url',
        'secret' => 'secret',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['url']);
});

test('POST /api/subscribers validates field max length', function () {
    $this->postJson('/api/subscribers', [
        'creator_id' => str_repeat('a', 256),
        'url' => 'https://example.com/webhook',
        'secret' => str_repeat('b', 256),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['creator_id', 'secret']);
});

test('GET /api/subscribers lists subscribers for creator_id', function () {
    Subscriber::create([
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/hook-1',
        'secret' => 'secret-1',
    ]);
    Subscriber::create([
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/hook-2',
        'secret' => 'secret-2',
    ]);
    Subscriber::create([
        'creator_id' => 'creator-2',
        'url' => 'https://example.com/other',
        'secret' => 'secret-3',
    ]);

    $response = $this->getJson('/api/subscribers?creator_id=creator-1');

    $response->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('per_page', 50)
        ->assertJsonCount(2, 'data')
        ->assertJsonMissingPath('data.0.secret')
        ->assertJsonPath('data.0.url', 'https://example.com/hook-1')
        ->assertJsonPath('data.1.url', 'https://example.com/hook-2');
});

test('GET /api/subscribers returns empty list when none exist', function () {
    $this->getJson('/api/subscribers?creator_id=unknown')
        ->assertOk()
        ->assertJsonPath('total', 0)
        ->assertJsonPath('data', []);
});

test('GET /api/subscribers supports pagination', function () {
    foreach (range(1, 3) as $i) {
        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => "https://example.com/hook-{$i}",
            'secret' => "secret-{$i}",
        ]);
    }

    $this->getJson('/api/subscribers?creator_id=creator-1&per_page=2&page=2')
        ->assertOk()
        ->assertJsonPath('per_page', 2)
        ->assertJsonPath('current_page', 2)
        ->assertJsonPath('total', 3)
        ->assertJsonCount(1, 'data');
});

test('GET /api/subscribers requires creator_id', function () {
    $this->getJson('/api/subscribers')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['creator_id']);
});

test('GET /api/subscribers validates per_page bounds', function () {
    $this->getJson('/api/subscribers?creator_id=creator-1&per_page=0')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);

    $this->getJson('/api/subscribers?creator_id=creator-1&per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

test('DELETE /api/subscribers/{subscriber} removes subscriber', function () {
    $subscriber = Subscriber::create([
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/webhook',
        'secret' => 'secret',
    ]);

    $this->deleteJson("/api/subscribers/{$subscriber->id}")
        ->assertNoContent();

    $this->assertDatabaseMissing('subscribers', ['id' => $subscriber->id]);
});

test('DELETE /api/subscribers/{subscriber} returns 404 for missing subscriber', function () {
    $this->deleteJson('/api/subscribers/99999')
        ->assertNotFound();
});
