<?php

namespace App\Jobs;

use App\Models\DeliveryAttempt;
use App\Models\Event;
use App\Models\Subscriber;
use App\Services\SubscriberCircuitBreaker;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Throwable;

class DeliveryWebhookJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public $tries = 4;

    public function __construct(
        public Event $event,
        public Subscriber $subscriber,
    ) {}

    public function backoff(): array
    {
        return [5, 25, 125];
    }

    public function handle(): void
    {
        $circuitBreaker = app(SubscriberCircuitBreaker::class);

        $this->subscriber->refresh();

        if (! $this->subscriber->isActive()) {
            return;
        }

        $payload = [
            'creator_id' => $this->event->creator_id,
            'type' => $this->event->type,
            'payload' => $this->event->payload,
        ];

        $json = json_encode($payload);
        $headers = [];

        if ($this->subscriber->secret) {
            $headers['X-Webhook-Signature'] = hash_hmac('sha256', $json, $this->subscriber->secret);
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders($headers)
                ->post($this->subscriber->url, $payload);

            $statusCode = $response->status();

            if ($response->successful()) {
                $this->recordAttempt('delivered', $statusCode);
                $circuitBreaker->recordSuccess($this->subscriber);

                return;
            }

            $this->recordAttempt('failed', $statusCode);
            $circuitBreaker->recordFailure($this->subscriber, $statusCode);

            if ($circuitBreaker->shouldFailFast($statusCode)) {
                $circuitBreaker->autoDisable(
                    $this->subscriber,
                    'http_'.$statusCode,
                    $statusCode,
                );

                return;
            }

            throw new Exception('Delivery failed');
        } catch (Throwable $e) {
            if (! $e instanceof Exception || $e->getMessage() !== 'Delivery failed') {
                $this->recordAttempt('failed', null);
                $circuitBreaker->recordFailure($this->subscriber, null);
            }

            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        $circuitBreaker = app(SubscriberCircuitBreaker::class);

        $this->subscriber->refresh();

        if (! $this->subscriber->isActive()) {
            return;
        }

        $this->recordAttempt('permanently_failed', null);
        $circuitBreaker->recordPermanentFailure($this->subscriber);
    }

    private function recordAttempt(string $status, ?int $responseCode): void
    {
        DeliveryAttempt::create([
            'event_id' => $this->event->id,
            'subscriber_id' => $this->subscriber->id,
            'attempt' => $this->attempts(),
            'status' => $status,
            'response_code' => $responseCode,
            'attempted_at' => now(),
        ]);
    }
}
