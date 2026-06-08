<?php

use App\Models\DeliveryAttempt;
use App\Models\Event;
use App\Models\Subscriber;
use Illuminate\Support\Str;

describe('GET /api/events/{event}/deliveries', function () {
    it('returns delivery attempts for an event', function () {
        $subscriber = Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
            'secret' => 'secret',
        ]);

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => ['order_id' => 42],
        ]);

        DeliveryAttempt::create([
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 1,
            'status' => 'delivered',
            'response_code' => 200,
            'attempted_at' => now()->subMinute(),
        ]);

        DeliveryAttempt::create([
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 2,
            'status' => 'failed',
            'response_code' => 500,
            'attempted_at' => now(),
        ]);

        $response = $this->getJson("/api/events/{$event->id}/deliveries");

        $response->assertOk()
            ->assertJsonPath('event_id', $event->id)
            ->assertJsonPath('type', 'order.created')
            ->assertJsonCount(2, 'deliveries')
            ->assertJsonStructure([
                'event_id',
                'type',
                'deliveries' => [
                    '*' => [
                        'subscriber_id',
                        'attempt',
                        'status',
                        'response_code',
                        'attempted_at',
                    ],
                ],
            ]);

        expect($response->json('deliveries.0.attempt'))->toBe(1);
        expect($response->json('deliveries.0.status'))->toBe('delivered');
        expect($response->json('deliveries.1.attempt'))->toBe(2);
        expect($response->json('deliveries.1.status'))->toBe('failed');
    });

    it('returns an empty deliveries list when none exist', function () {
        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => ['order_id' => 1],
        ]);

        $response = $this->getJson("/api/events/{$event->id}/deliveries");

        $response->assertOk()
            ->assertJsonPath('event_id', $event->id)
            ->assertJsonPath('deliveries', []);
    });

    it('returns 404 for a missing event', function () {
        $missingId = (string) Str::uuid();

        $response = $this->getJson("/api/events/{$missingId}/deliveries");

        $response->assertNotFound();
    });
});
