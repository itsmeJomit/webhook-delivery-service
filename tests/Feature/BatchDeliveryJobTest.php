<?php

use App\Jobs\BatchDeliveryJob;
use App\Jobs\DeliveryWebhookJob;
use App\Models\Event;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

describe('BatchDeliveryJob', function () {
    it('queues a delivery job for each subscriber in the batch', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => ['order_id' => 1],
        ]);

        $subscribers = collect([
            Subscriber::create([
                'creator_id' => 'creator-1',
                'url' => 'https://example.com/a',
                'secret' => 'secret-a',
            ]),
            Subscriber::create([
                'creator_id' => 'creator-1',
                'url' => 'https://example.com/b',
                'secret' => 'secret-b',
            ]),
            Subscriber::create([
                'creator_id' => 'creator-1',
                'url' => 'https://example.com/c',
                'secret' => 'secret-c',
            ]),
        ]);

        $job = new BatchDeliveryJob($event->id, $subscribers->pluck('id')->all());
        $job->handle();

        Queue::assertPushed(DeliveryWebhookJob::class, 3);
        Queue::assertPushed(
            DeliveryWebhookJob::class,
            fn (DeliveryWebhookJob $job) => (string) $job->event->id === (string) $event->id
                && $job->subscriber->id === $subscribers[0]->id
        );
    });

    it('ignores subscriber ids that are not in the database', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'ping',
            'payload' => [],
        ]);

        $subscriber = Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/only',
            'secret' => 'secret',
        ]);

        $job = new BatchDeliveryJob($event->id, [$subscriber->id, 99999]);
        $job->handle();

        Queue::assertPushed(DeliveryWebhookJob::class, 1);
    });
});
