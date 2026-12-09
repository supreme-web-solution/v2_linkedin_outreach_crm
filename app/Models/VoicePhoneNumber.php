<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class VoicePhoneNumber extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee_charged_at' => 'datetime',
            'shared' => 'boolean',
        ];
    }

    /** Numbers the platform owner bought for every workspace to call from. */
    public function scopeShared(Builder $query): Builder
    {
        return $query->where('shared', true);
    }

    /** Numbers a workspace bought or connected for itself. */
    public function scopeOwnedBy(Builder $query, int $organizationId): Builder
    {
        return $query->where('shared', false)->where('organization_id', $organizationId);
    }

    /**
     * The numbers this workspace calls from right now: the shared ones while the owner has
     * shared numbers turned on, otherwise its own.
     */
    public function scopeAvailableTo(Builder $query, int $organizationId): Builder
    {
        return config('ai_calling.numbers.shared_mode')
            ? $query->shared()
            : $query->ownedBy($organizationId);
    }
}
