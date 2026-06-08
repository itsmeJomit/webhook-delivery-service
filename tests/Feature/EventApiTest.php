<?php

use App\Jobs\FanOutEventJob;
use App\Models\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    RateLimiter::clear('events:creator-1');
    RateLimiter::clear('events:rate-creator');
    RateLimiter::clear('events:creator-a');
    RateLimiter::clear('events:creator-b');
});

describe('POST /api/events', function () {
    it('accepts an event and dispatches fan-out', function () {
        Queue::fake();

        $response = $this->postJson('/api/events', [
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => json_encode(['order_id' => 42]),
        ]);

        $response->assertAccepted()
            ->assertJsonStructure(['event_id']);

        $eventId = $response->json('event_id');
        expect(Str::isUuid($eventId))->toBeTrue();

        $this->assertDatabaseHas('events', [
            'id' => $eventId,
            'creator_id' => 'creator-1',
            'type' => 'order.created',
        ]);

        $event = Event::findOrFail($eventId);
        expect($event->payload)->toBe(['order_id' => 42]);

        Queue::assertPushed(FanOutEventJob::class, 1);
        Queue::assertPushed(
            FanOutEventJob::class,
            fn (FanOutEventJob $job) => (string) $job->event->id === (string) $eventId
        );
    });

    it('validates required fields', function (array $payload, string $field) {
        Queue::fake();

        $response = $this->postJson('/api/events', $payload);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        Queue::assertNothingPushed();
    })->with([
        'creator_id' => [['type' => 't', 'payload' => '{}'], 'creator_id'],
        'type' => [['creator_id' => 'c', 'payload' => '{}'], 'type'],
        'payload' => [['creator_id' => 'c', 'type' => 't'], 'payload'],
    ]);

    it('rejects invalid json payload', function () {
        Queue::fake();

        $response = $this->postJson('/api/events', [
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => 'not-json',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['payload']);

        Queue::assertNothingPushed();
    });

    it('returns the same event for duplicate idempotency keys', function () {
        Queue::fake();

        $headers = ['Idempotency-Key' => 'idem-key-123'];
        $body = [
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => json_encode(['order_id' => 1]),
        ];

        $first = $this->postJson('/api/events', $body, $headers);
        $second = $this->postJson('/api/events', $body, $headers);

        $first->assertAccepted();
        $second->assertOk()
            ->assertJsonPath('event_id', $first->json('event_id'));

        expect(Event::count())->toBe(1);
        Queue::assertPushed(FanOutEventJob::class, 1);
    });

    it('allows the same idempotency key for different creators', function () {
        Queue::fake();

        $headers = ['Idempotency-Key' => 'shared-key'];
        $bodyA = [
            'creator_id' => 'creator-a',
            'type' => 'order.created',
            'payload' => json_encode(['id' => 1]),
        ];
        $bodyB = [
            'creator_id' => 'creator-b',
            'type' => 'order.created',
            'payload' => json_encode(['id' => 2]),
        ];

        $responseA = $this->postJson('/api/events', $bodyA, $headers);
        $responseB = $this->postJson('/api/events', $bodyB, $headers);

        $responseA->assertAccepted();
        $responseB->assertAccepted();
        expect($responseA->json('event_id'))->not->toBe($responseB->json('event_id'));
        expect(Event::count())->toBe(2);
        Queue::assertPushed(FanOutEventJob::class, 2);
    });

    it('creates separate events when no idempotency key is provided', function () {
        Queue::fake();

        $body = [
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => json_encode(['order_id' => 1]),
        ];

        $first = $this->postJson('/api/events', $body);
        $second = $this->postJson('/api/events', $body);

        $first->assertAccepted();
        $second->assertAccepted();
        expect($first->json('event_id'))->not->toBe($second->json('event_id'));
        expect(Event::count())->toBe(2);
        Queue::assertPushed(FanOutEventJob::class, 2);
    });

    it('rate limits events to 60 requests per minute per creator', function () {
        Queue::fake();

        $body = [
            'creator_id' => 'rate-creator',
            'type' => 'order.created',
            'payload' => json_encode(['n' => 1]),
        ];

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/events', $body)->assertAccepted();
        }

        $response = $this->postJson('/api/events', $body);

        $response->assertStatus(429)
            ->assertJsonPath('message', 'Too many requests. Please try again later.')
            ->assertHeader('Retry-After');
    });

    it('rate limits creators independently', function () {
        Queue::fake();

        $bodyA = [
            'creator_id' => 'creator-a',
            'type' => 'order.created',
            'payload' => json_encode(['creator' => 'a']),
        ];
        $bodyB = [
            'creator_id' => 'creator-b',
            'type' => 'order.created',
            'payload' => json_encode(['creator' => 'b']),
        ];

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/events', $bodyA)->assertAccepted();
        }

        $this->postJson('/api/events', $bodyA)->assertStatus(429);
        $this->postJson('/api/events', $bodyB)->assertAccepted();
    });
});
