<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\Subscriber;
use App\Models\Event;

class FanOutEventJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const BATCH_SIZE = 1000;

    public function __construct(public Event $event) {}

    public function handle(): void
    {
        Subscriber::query()
            ->where('creator_id', $this->event->creator_id)
            ->active()
            ->chunkById(self::BATCH_SIZE, function ($subscribers) {
                BatchDeliveryJob::dispatch(
                    $this->event->id,
                    $subscribers->pluck('id')->all(),
                );
            });
    }
}
