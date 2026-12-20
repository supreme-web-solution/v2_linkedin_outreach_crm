<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProviderIncident extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $fillable = [
        'service',
        'kind',
        'status',
        'message',
        'http_status',
        'endpoint',
        'reference',
        'account_id',
        'occurrences',
        'first_seen_at',
        'last_seen_at',
        'resolved_at',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }
}
