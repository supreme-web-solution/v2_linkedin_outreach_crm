<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoiceAgent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'knowledge' => 'array',
            'qualification_questions' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(VoiceAgentVersion::class, 'agent_id');
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(VoiceCampaign::class, 'agent_id');
    }
}
