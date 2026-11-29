<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoiceAuditLog extends Model
{
    protected $guarded = [];

    /**
     * What a customer sees. Failures are ours to fix, so they go to the admin error log
     * instead (AppErrorRecorder picks them up from the log line written alongside).
     */
    public function scopeForCustomers(Builder $query): Builder
    {
        return $query->where('severity', '!=', 'error')
            ->whereNotIn('action', ['number_connect_failed', 'stale_call_recovered']);
    }

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
