<?php

use App\Jobs\BatchDeliveryJob;
use App\Jobs\FanOutEventJob;
use App\Models\Event;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

describe('FanOutEventJob', function () {
    it('queues one batch job per chunk of subscribers for the creator', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => ['order_id' => 1],
        ]);

        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/a',
            'secret' => 'a',
        ]);
        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/b',
            'secret' => 'b',
        ]);
        Subscriber::create([
            'creator_id' => 'creator-2',
            'url' => 'https://example.com/other',
            'secret' => 'c',
        ]);

        (new FanOutEventJob($event))->handle();

        Queue::assertPushed(BatchDeliveryJob::class, 1);
        Queue::assertPushed(
            BatchDeliveryJob::class,
            fn (BatchDeliveryJob $job) => $job->eventId === $event->id
                && count($job->subscriberIds) === 2
        );
    });

    it('queues multiple batch jobs when subscribers exceed the batch size', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'bulk',
            'payload' => [],
        ]);

        foreach (range(1, FanOutEventJob::BATCH_SIZE + 1) as $i) {
            Subscriber::create([
                'creator_id' => 'creator-1',
                'url' => "https://example.com/{$i}",
                'secret' => "secret-{$i}",
            ]);
        }

        (new FanOutEventJob($event))->handle();

        Queue::assertPushed(BatchDeliveryJob::class, 2);
        Queue::assertPushed(
            BatchDeliveryJob::class,
            fn (BatchDeliveryJob $job) => count($job->subscriberIds) === FanOutEventJob::BATCH_SIZE
        );
        Queue::assertPushed(
            BatchDeliveryJob::class,
            fn (BatchDeliveryJob $job) => count($job->subscriberIds) === 1
        );
    });

    it('does not queue batch jobs for auto-disabled subscribers', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'order.created',
            'payload' => [],
        ]);

        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/active',
            'secret' => 'a',
            'status' => Subscriber::STATUS_ACTIVE,
        ]);
        Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/dead',
            'secret' => 'b',
            'status' => Subscriber::STATUS_AUTO_DISABLED,
            'disabled_at' => now(),
            'disabled_reason' => 'http_404',
        ]);

        (new FanOutEventJob($event))->handle();

        Queue::assertPushed(BatchDeliveryJob::class, 1);
        Queue::assertPushed(
            BatchDeliveryJob::class,
            fn (BatchDeliveryJob $job) => count($job->subscriberIds) === 1
        );
    });

    it('queues no batch jobs when the creator has no subscribers', function () {
        Queue::fake();

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-empty',
            'type' => 'ping',
            'payload' => [],
        ]);

        (new FanOutEventJob($event))->handle();

        Queue::assertNothingPushed();
    });
});
