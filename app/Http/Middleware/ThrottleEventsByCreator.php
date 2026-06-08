<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ThrottleEventsByCreator
{
    public function handle(Request $request, Closure $next): Response
    {
        $creatorId = $request->input('creator_id');

        if ($creatorId) {
            $key = 'events:' . $creatorId;

            if (RateLimiter::tooManyAttempts($key, 60)) {
                $retryAfter = RateLimiter::availableIn($key);

                return response()->json([
                    'message' => 'Too many requests. Please try again later.',
                ], 429)->header('Retry-After', $retryAfter);
            }

            RateLimiter::hit($key, 60);
        }

        return $next($request);
    }
}
