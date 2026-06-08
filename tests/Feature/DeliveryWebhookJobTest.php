<?php

use App\Jobs\DeliveryWebhookJob;
use App\Models\DeliveryAttempt;
use App\Models\Event;
use App\Models\Subscriber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function deliveryWebhookFixtures(): array
{
    $subscriber = Subscriber::create([
        'creator_id' => 'creator-1',
        'url' => 'https://example.com/webhook',
        'secret' => 'webhook-secret',
    ]);

    $event = Event::create([
        'id' => (string) Str::uuid(),
        'creator_id' => 'creator-1',
        'type' => 'order.created',
        'payload' => ['order_id' => 42],
    ]);

    return [$event, $subscriber];
}

function deliveryJobWithAttempts(Event $event, Subscriber $subscriber, int $attempt): DeliveryWebhookJob
{
    $job = new DeliveryWebhookJob($event, $subscriber);
    $job->job = new class($attempt)
    {
        public function __construct(private int $attempt) {}

        public function attempts(): int
        {
            return $this->attempt;
        }
    };

    return $job;
}

function expectedWebhookPayload(Event $event): array
{
    return [
        'creator_id' => $event->creator_id,
        'type' => $event->type,
        'payload' => $event->payload,
    ];
}

describe('DeliveryWebhookJob configuration', function () {
    it('is configured for four attempts', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        $job = new DeliveryWebhookJob($event, $subscriber);

        expect($job->tries)->toBe(4);
    });

    it('uses exponential backoff of 5, 25, and 125 seconds', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        $job = new DeliveryWebhookJob($event, $subscriber);

        expect($job->backoff())->toBe([5, 25, 125]);
    });
});

describe('DeliveryWebhookJob successful delivery', function () {
    it('posts the event payload and records a delivered attempt', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();
        $payload = expectedWebhookPayload($event);

        Http::fake([
            'https://example.com/webhook' => Http::response('ok', 200),
        ]);

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        Http::assertSent(function (Request $request) use ($payload) {
            return $request->url() === 'https://example.com/webhook'
                && $request->method() === 'POST'
                && $request->data() === $payload;
        });

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 1,
            'status' => 'delivered',
            'response_code' => 200,
        ]);

        expect(DeliveryAttempt::count())->toBe(1);
    });

    it('sends an HMAC signature when the subscriber has a secret', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();
        $payload = expectedWebhookPayload($event);
        $json = json_encode($payload);
        $expectedSignature = hash_hmac('sha256', $json, 'webhook-secret');

        Http::fake([
            'https://example.com/webhook' => Http::response('ok', 200),
        ]);

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        Http::assertSent(function (Request $request) use ($expectedSignature) {
            return $request->hasHeader('X-Webhook-Signature', $expectedSignature);
        });
    });

    it('does not send a signature when the subscriber has no secret', function () {
        $subscriber = Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/no-secret',
            'secret' => null,
        ]);

        $event = Event::create([
            'id' => (string) Str::uuid(),
            'creator_id' => 'creator-1',
            'type' => 'ping',
            'payload' => ['ok' => true],
        ]);

        Http::fake([
            'https://example.com/no-secret' => Http::response('ok', 200),
        ]);

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        Http::assertSent(function (Request $request) {
            return ! $request->hasHeader('X-Webhook-Signature');
        });
    });
    it('successfully delivers after one retry', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();
    
        Http::fake([
            'https://example.com/webhook' => Http::sequence()
                ->push('error', 500)
                ->push('ok', 200),
        ]);
    
        // First attempt fails
        $job = deliveryJobWithAttempts($event, $subscriber, 1);
    
        expect(fn () => $job->handle())
            ->toThrow(Exception::class);
    
        // Retry succeeds
        $retryJob = deliveryJobWithAttempts($event, $subscriber, 2);
    
        $retryJob->handle();
    
        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'attempt' => 1,
            'status' => 'failed',
        ]);
    
        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'attempt' => 2,
            'status' => 'delivered',
            'response_code' => 200,
        ]);
    });
});

describe('DeliveryWebhookJob failed delivery', function () {
    it('records failed attempts and rethrows on non-successful HTTP responses', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake([
            'https://example.com/webhook' => Http::response('error', 500),
        ]);

        $job = deliveryJobWithAttempts($event, $subscriber, 1);

        expect(fn () => $job->handle())->toThrow(Exception::class, 'Delivery failed');

        expect(DeliveryAttempt::where('event_id', $event->id)->where('status', 'failed')->count())
            ->toBe(1);

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 1,
            'status' => 'failed',
            'response_code' => 500,
        ]);
    });

    it('records a failed attempt when the HTTP client throws', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        $job = deliveryJobWithAttempts($event, $subscriber, 2);

        expect(fn () => $job->handle())->toThrow(ConnectionException::class);

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 2,
            'status' => 'failed',
            'response_code' => null,
        ]);
    });
});

describe('DeliveryWebhookJob permanent failure', function () {
    it('records a permanently_failed attempt when the job exhausts retries', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake([
            'https://example.com/webhook' => Http::response('error', 500),
        ]);

        $job = deliveryJobWithAttempts($event, $subscriber, 4);

        try {
            $job->handle();
        } catch (Throwable $e) {
            $job->failed($e);
        }

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 4,
            'status' => 'permanently_failed',
            'response_code' => null,
        ]);
    });

    it('simulates the full four-attempt retry lifecycle ending in permanently_failed', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake([
            'https://example.com/webhook' => Http::response('error', 503),
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $job = deliveryJobWithAttempts($event, $subscriber, $attempt);

            try {
                $job->handle();
            } catch (Throwable $e) {
                if ($attempt === 4) {
                    $job->failed($e);
                }
            }
        }

        expect(DeliveryAttempt::where('status', 'delivered')->count())->toBe(0);
        expect(DeliveryAttempt::where('status', 'permanently_failed')->count())->toBe(1);
        expect(DeliveryAttempt::where('status', 'failed')->count())->toBeGreaterThan(0);

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id' => $event->id,
            'subscriber_id' => $subscriber->id,
            'attempt' => 4,
            'status' => 'permanently_failed',
        ]);
    });

    it('maps retry attempts to the configured backoff delays', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();
        $job = new DeliveryWebhookJob($event, $subscriber);
        $backoff = $job->backoff();

        expect($backoff)->toHaveCount(3);
        expect($backoff[0])->toBe(5);
        expect($backoff[1])->toBe(25);
        expect($backoff[2])->toBe(125);

        // 4 tries: initial attempt + 3 retries delayed by 5s, 25s, then 125s.
        expect($job->tries)->toBe(count($backoff) + 1);
    });

});
