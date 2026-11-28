<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoiceUsageLedger extends Model
{
    protected $guarded = [];

    protected $table = 'voice_usage_ledger';

    protected function casts(): array
    {
        return [

        ];
    }
}
