<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEventRequest;
use App\Models\Event;
use App\Jobs\FanOutEventJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

class EventController extends Controller
{
    public function store(StoreEventRequest $request)
    {
        if ($request->idempotency_key) {
            $existing = Event::where('creator_id', $request->creator_id)
                ->where('idempotency_key', $request->idempotency_key)
                ->first();

            if ($existing) {
                return response()->json([
                    'event_id' => $existing->id,
                ]);
            }
        }

        try {
            $event = Event::create([
                'id' => Str::uuid(),
                'creator_id' => $request->creator_id,
                'idempotency_key' => $request->idempotency_key,
                'type' => $request->type,
                'payload' => $request->payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            $event = Event::where('creator_id', $request->creator_id)
                ->where('idempotency_key', $request->idempotency_key)
                ->firstOrFail();

            return response()->json([
                'event_id' => $event->id,
            ]);
        }

        FanOutEventJob::dispatch($event);

        return response()->json([
            'event_id' => $event->id,
        ], 202);
    }

    public function deliveries(Event $event)
    {
        $event->load('deliveries.subscriber');
        return response()->json([
            'event_id' => $event->id,
            'type' => $event->type,
            'deliveries' => $event->deliveries()
                ->orderBy('attempted_at')
                ->get()
                ->map(fn ($d) => [
                    'subscriber_id' => $d->subscriber_id,
                    'attempt' => $d->attempt,
                    'status' => $d->status,
                    'url' => $d->subscriber->url,
                    'response_code' => $d->response_code,
                    'attempted_at' => $d->attempted_at,
                ]),
        ]);
    }
}
