<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeatureRequest extends Model
{
    public const TYPES = ['New feature', 'Integration', 'Automation', 'AI enhancement', 'Workflow improvement'];

    protected $fillable = ['user_id', 'type', 'title', 'details'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
