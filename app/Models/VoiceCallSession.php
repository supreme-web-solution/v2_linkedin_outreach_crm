<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoiceCallSession extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'analysis' => 'array',
            'followups' => 'array',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public const ACTIVE_STATUSES = ['queued', 'dialing', 'ongoing'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(VoiceCampaign::class, 'campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(VoiceContact::class, 'contact_id');
    }

    public function campaignContact(): BelongsTo
    {
        return $this->belongsTo(VoiceCampaignContact::class, 'campaign_contact_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(VoiceAgent::class, 'agent_id');
    }
}
