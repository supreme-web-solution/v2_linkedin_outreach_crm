<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoiceCampaign extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'calling_days' => 'array',
            'starts_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(VoiceAgent::class, 'agent_id');
    }

    public function phoneNumber(): BelongsTo
    {
        return $this->belongsTo(VoicePhoneNumber::class, 'phone_number_id');
    }

    public function campaignContacts(): HasMany
    {
        return $this->hasMany(VoiceCampaignContact::class, 'campaign_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(VoiceCallSession::class, 'campaign_id');
    }
}
