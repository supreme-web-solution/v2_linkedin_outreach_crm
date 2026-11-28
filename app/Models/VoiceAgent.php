<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VoiceAgent extends Model
{
    /** Deleted agents are only kept so past calls and campaigns can still name them. */
    public const STATUS_DELETED = 'deleted';

    /** An agent cannot be deleted while a campaign in one of these states uses it. */
    public const BLOCKING_CAMPAIGN_STATUSES = ['draft', 'running', 'paused'];

    /** The settings captured each time an agent is published. */
    public const PUBLISHED_FIELDS = [
        'name', 'business_name', 'template', 'objective', 'voice_id', 'language', 'personality',
        'speaking_speed', 'opening_line', 'knowledge', 'qualification_questions', 'restrictions', 'transfer_number',
    ];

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

    public function latestVersion(): HasOne
    {
        return $this->hasOne(VoiceAgentVersion::class, 'agent_id')->ofMany('version', 'max');
    }

    /** True when a live agent was edited and the edits have not been published yet. */
    public function hasUnpublishedChanges(): bool
    {
        $published = $this->latestVersion?->snapshot;

        // Loose comparison: the saved order of knowledge entries does not matter.
        return $this->status === 'published' && is_array($published) && $published != $this->only(self::PUBLISHED_FIELDS);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(VoiceCampaign::class, 'agent_id');
    }
}
