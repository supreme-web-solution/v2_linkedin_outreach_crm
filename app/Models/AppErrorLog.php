<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppErrorLog extends Model
{
    use Prunable;

    public const KEEP_DAYS = 90;

    protected $table = 'app_error_logs';

    protected $fillable = [
        'source',
        'user_id',
        'organization_id',
        'activity',
        'page',
        'channel',
        'account_id',
        'status',
        'error_type',
        'title',
        'detail',
        'endpoint',
        'reference',
        'fingerprint',
        'occurrences',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'occurrences' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::query()->where('last_seen_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
