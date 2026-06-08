<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Subscriber extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_AUTO_DISABLED = 'auto_disabled';

    protected $fillable = [
        'creator_id',
        'url',
        'secret',
        'status',
        'consecutive_failures',
        'last_response_code',
        'last_success_at',
        'last_failure_at',
        'disabled_at',
        'disabled_reason',
    ];

    protected $hidden = [
        'secret',
    ];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'consecutive_failures' => 0,
    ];

    protected function casts(): array
    {
        return [
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    protected function secret(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? Crypt::decryptString($value) : null,
            set: fn (?string $value) => $value ? Crypt::encryptString($value) : null,
        );
    }
}
