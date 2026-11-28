<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoiceContact extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'do_not_call' => 'boolean',
            'consent_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function consentEvents(): HasMany
    {
        return $this->hasMany(VoiceConsentEvent::class, 'contact_id');
    }
}
