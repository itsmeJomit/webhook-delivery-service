<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SubscriberController;
use App\Http\Controllers\EventController;

Route::get('/', function () {
    return response()->json([
        'message' => 'Hello World'
    ]);
});

Route::get('/subscribers', [
    SubscriberController::class,
    'index'
]);

Route::post('/subscribers', [
    SubscriberController::class,
    'store'
]);

Route::patch('/subscribers/{subscriber}', [
    SubscriberController::class,
    'update',
]);

Route::delete('/subscribers/{subscriber}', [
    SubscriberController::class,
    'destroy'
]);

Route::post('/events', [
    EventController::class,
    'store',
])->middleware('throttle.events');

Route::get('/events/{event}/deliveries', [
    EventController::class,
    'deliveries'
]);