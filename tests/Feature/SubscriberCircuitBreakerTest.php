<?php

use App\Jobs\DeliveryWebhookJob;
use App\Models\Event;
use App\Models\Subscriber;
use App\Services\SubscriberCircuitBreaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

describe('subscriber circuit breaker', function () {
    it('auto-disables a subscriber when a dead URL returns 404', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake([
            'https://example.com/webhook' => Http::response('not found', 404),
        ]);

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        $subscriber->refresh();
        expect($subscriber->status)->toBe(Subscriber::STATUS_AUTO_DISABLED);
        expect($subscriber->disabled_reason)->toBe('http_404');
        expect($subscriber->last_response_code)->toBe(404);
    });

    it('does not auto-disable on rate limiting so the job can retry', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        Http::fake([
            'https://example.com/webhook' => Http::response('slow down', 429),
        ]);

        $job = deliveryJobWithAttempts($event, $subscriber, 1);

        expect(fn () => $job->handle())->toThrow(Exception::class);

        $subscriber->refresh();
        expect($subscriber->status)->toBe(Subscriber::STATUS_ACTIVE);
        expect($subscriber->consecutive_failures)->toBe(0);
    });

    it('auto-disables after ten consecutive permanent failures', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();
        $circuitBreaker = app(SubscriberCircuitBreaker::class);

        Http::fake([
            'https://example.com/webhook' => Http::response('error', 503),
        ]);

        foreach (range(1, SubscriberCircuitBreaker::CONSECUTIVE_FAILURE_THRESHOLD) as $cycle) {
            $job = deliveryJobWithAttempts($event, $subscriber, 4);

            try {
                $job->handle();
            } catch (Throwable $e) {
                $job->failed($e);
            }

            $subscriber->refresh();
        }

        expect($subscriber->status)->toBe(Subscriber::STATUS_AUTO_DISABLED);
        expect($subscriber->disabled_reason)->toBe('consecutive_permanent_failures');
        expect($subscriber->consecutive_failures)->toBe(SubscriberCircuitBreaker::CONSECUTIVE_FAILURE_THRESHOLD);
    });

    it('resets consecutive failures after a successful delivery', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        $subscriber->update([
            'consecutive_failures' => 5,
            'last_failure_at' => now(),
        ]);

        Http::fake([
            'https://example.com/webhook' => Http::response('ok', 200),
        ]);

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        $subscriber->refresh();
        expect($subscriber->consecutive_failures)->toBe(0);
        expect($subscriber->last_success_at)->not->toBeNull();
    });

    it('skips delivery when the subscriber is already auto-disabled', function () {
        [$event, $subscriber] = deliveryWebhookFixtures();

        $subscriber->update([
            'status' => Subscriber::STATUS_AUTO_DISABLED,
            'disabled_at' => now(),
            'disabled_reason' => 'http_404',
        ]);

        Http::fake();

        deliveryJobWithAttempts($event, $subscriber, 1)->handle();

        Http::assertNothingSent();
        expect(\App\Models\DeliveryAttempt::count())->toBe(0);
    });
});

describe('PATCH /api/subscribers/{subscriber}', function () {
    it('re-enables an auto-disabled subscriber', function () {
        $subscriber = Subscriber::create([
            'creator_id' => 'creator-1',
            'url' => 'https://example.com/webhook',
            'secret' => 'secret',
            'status' => Subscriber::STATUS_AUTO_DISABLED,
            'consecutive_failures' => 10,
            'disabled_at' => now(),
            'disabled_reason' => 'http_404',
        ]);

        $response = $this->patchJson("/api/subscribers/{$subscriber->id}", [
            'status' => 'active',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', Subscriber::STATUS_ACTIVE)
            ->assertJsonPath('consecutive_failures', 0)
            ->assertJsonPath('disabled_reason', null);

        $this->assertDatabaseHas('subscribers', [
            'id' => $subscriber->id,
            'status' => Subscriber::STATUS_ACTIVE,
            'disabled_reason' => null,
        ]);
    });
});
