<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListSubscribersRequest;
use App\Http\Requests\StoreSubscriberRequest;
use App\Http\Requests\UpdateSubscriberRequest;
use App\Models\Subscriber;
use App\Services\SubscriberCircuitBreaker;

class SubscriberController extends Controller
{
    public function index(ListSubscribersRequest $request)
    {
        $subscribers = Subscriber::where('creator_id', $request->creator_id)
            ->orderBy('id')
            ->paginate($request->integer('per_page', 50));

        return response()->json($subscribers);
    }

    public function store(StoreSubscriberRequest $request)
    {
        $subscriber = Subscriber::create([
            'creator_id' => $request->creator_id,
            'url' => $request->url,
            'secret' => $request->secret,
        ]);
    
        return response()->json($subscriber, 201);
    }

    public function update(
        UpdateSubscriberRequest $request,
        Subscriber $subscriber,
        SubscriberCircuitBreaker $circuitBreaker,
    ) {
        if ($request->status === Subscriber::STATUS_ACTIVE) {
            $circuitBreaker->reactivate($subscriber);
        }

        return response()->json($subscriber->fresh());
    }

    public function destroy(Subscriber $subscriber)
    {
        $subscriber->delete();
        return response()->json(null, 204);
    }
}
