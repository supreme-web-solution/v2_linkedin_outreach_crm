<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoicePhoneNumber extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fee_charged_at' => 'datetime',
        ];
    }
}
