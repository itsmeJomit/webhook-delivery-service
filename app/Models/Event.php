<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'creator_id',
        'idempotency_key',
        'type',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function deliveries()
    {
        return $this->hasMany(DeliveryAttempt::class);
    }

}
