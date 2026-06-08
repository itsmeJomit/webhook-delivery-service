<?php

use App\Models\Subscriber;
use Illuminate\Support\Facades\Crypt;

describe('GET /api/subscribers', function () {
    it('lists subscribers for a creator', function () {
        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/hook-a',
            'secret' => 'secret-a',
        ]);
        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/hook-b',
            'secret' => 'secret-b',
        ]);
        Subscriber::create([
            'creator_id' => 'creator-2',
            'url' => 'https://example.com/other',
            'secret' => 'secret-c',
        ]);

        $response = $this->getJson('/api/subscribers?creator_id=creator-1');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('per_page', 50)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'creator_id', 'url', 'status', 'created_at', 'updated_at'],
                ],
                'current_page',
                'last_page',
            ]);

        expect($response->json('data.0.secret'))->toBeNull();
        expect($response->json('data.1.secret'))->toBeNull();
        expect(collect($response->json('data'))->pluck('creator_id')->unique()->all())
            ->toBe(['creator-1']);
    });

    it('returns an empty list when no subscribers exist', function () {
        $response = $this->getJson('/api/subscribers?creator_id=creator-empty');

        $response->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('total', 0);
    });

    it('supports pagination', function () {
        foreach (range(1, 3) as $i) {
            Subscriber::create([
                'creator_id' => 'creator-1',
                'url' => "https://example.com/hook-{$i}",
                'secret' => "secret-{$i}",
            ]);
        }

        $response = $this->getJson('/api/subscribers?creator_id=creator-1&per_page=2&page=2');

        $response->assertOk()
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data');
    });

    it('requires creator_id', function () {
        $response = $this->getJson('/api/subscribers');

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['creator_id']);
    });

    it('rejects invalid per_page values', function () {
        $response = $this->getJson('/api/subscribers?creator_id=creator-1&per_page=0');

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);
    });
});

describe('POST /api/subscribers', function () {
    it('creates a subscriber', function () {
        $response = $this->postJson('/api/subscribers', [
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
            'secret' => 'my-secret',
        ]);

        $response->assertCreated()
            ->assertJsonPath('creator_id', 'creator-1')
            ->assertJsonPath('url', 'https://example.com/webhook')
            ->assertJsonMissing(['secret']);

        $this->assertDatabaseHas('subscribers', [
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
        ]);

        $subscriber = Subscriber::first();
        expect($subscriber->secret)->toBe('my-secret');
        expect(Crypt::decryptString($subscriber->getRawOriginal('secret')))->toBe('my-secret');
    });

    it('validates required fields', function (array $payload, string $field) {
        $response = $this->postJson('/api/subscribers', $payload);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'creator_id' => [['url' => 'https://example.com', 'secret' => 's'], 'creator_id'],
        'url' => [['creator_id' => 'creator-1', 'secret' => 's'], 'url'],
        'secret' => [['creator_id' => 'creator-1', 'url' => 'https://example.com'], 'secret'],
    ]);

    it('rejects invalid urls', function () {
        $response = $this->postJson('/api/subscribers', [
            'creator_id' => 'creator-1',
            'url' => 'not-a-url',
            'secret' => 'secret',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['url']);
    });
});

describe('DELETE /api/subscribers/{subscriber}', function () {
    it('deletes a subscriber', function () {
        $subscriber = Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
            'secret' => 'secret',
        ]);

        $response = $this->deleteJson("/api/subscribers/{$subscriber->id}");

        $response->assertNoContent();
        $this->assertDatabaseMissing('subscribers', ['id' => $subscriber->id]);
    });

    it('returns 404 for a missing subscriber', function () {
        $response = $this->deleteJson('/api/subscribers/99999');

        $response->assertNotFound();
    });
});
