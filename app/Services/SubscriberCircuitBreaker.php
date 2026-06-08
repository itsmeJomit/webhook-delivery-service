<?php

namespace App\Services;

use App\Models\Subscriber;

class SubscriberCircuitBreaker
{
    public const CONSECUTIVE_FAILURE_THRESHOLD = 10;

    public const FAIL_FAST_CODES = [401, 403, 404, 410];

    public function shouldFailFast(?int $responseCode): bool
    {
        return $responseCode !== null
            && in_array($responseCode, self::FAIL_FAST_CODES, true);
    }

    public function recordSuccess(Subscriber $subscriber): void
    {
        $subscriber->update([
            'consecutive_failures' => 0,
            'last_success_at' => now(),
        ]);
    }

    public function recordFailure(Subscriber $subscriber, ?int $responseCode): void
    {
        $subscriber->update([
            'last_failure_at' => now(),
            'last_response_code' => $responseCode,
        ]);
    }

    public function recordPermanentFailure(Subscriber $subscriber): void
    {
        $subscriber->increment('consecutive_failures');
        $subscriber->refresh();

        if ($subscriber->consecutive_failures >= self::CONSECUTIVE_FAILURE_THRESHOLD) {
            $this->autoDisable(
                $subscriber,
                'consecutive_permanent_failures',
                $subscriber->last_response_code,
            );
        }
    }

    public function autoDisable(
        Subscriber $subscriber,
        string $reason,
        ?int $responseCode = null,
    ): void {
        if (! $subscriber->isActive()) {
            return;
        }

        $subscriber->update([
            'status' => Subscriber::STATUS_AUTO_DISABLED,
            'disabled_at' => now(),
            'disabled_reason' => $reason,
            'last_failure_at' => now(),
            'last_response_code' => $responseCode ?? $subscriber->last_response_code,
        ]);
    }

    public function reactivate(Subscriber $subscriber): void
    {
        $subscriber->update([
            'status' => Subscriber::STATUS_ACTIVE,
            'consecutive_failures' => 0,
            'disabled_at' => null,
            'disabled_reason' => null,
        ]);
    }
}
