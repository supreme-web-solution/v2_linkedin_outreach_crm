<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoiceSetting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kill_switch' => 'boolean',
            'recording_enabled' => 'boolean',
            'unlimited' => 'boolean',
            'allowed_countries' => 'array',
            'blocked_countries' => 'array',
        ];
    }
}
