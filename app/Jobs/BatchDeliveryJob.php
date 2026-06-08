<?php

namespace App\Jobs;

use App\Models\Event;
use App\Models\Subscriber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

class BatchDeliveryJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(
        public string $eventId,
        public array $subscriberIds,
    ) {}

    public function handle(): void
    {
        $event = Event::findOrFail($this->eventId);

        Subscriber::query()
            ->whereIn('id', $this->subscriberIds)
            ->orderBy('id')
            ->each(function (Subscriber $subscriber) use ($event) {
                DeliveryWebhookJob::dispatch($event, $subscriber);
            });
    }
}
