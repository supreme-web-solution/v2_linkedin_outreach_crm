<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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

    /** Starts the key of a call someone placed to hear an agent, outside any campaign. */
    public const TEST_KEY_PREFIX = 'test-';

    /** Leaves out calls that were cancelled before anyone's phone could ring. */
    public function scopeCountsAsCall(Builder $query): void
    {
        $query->where('status', '!=', 'skipped')
            ->where(fn (Builder $q) => $q->whereNull('error')->orWhere('error', '!=', 'never_dispatched'));
    }

    public function isTest(): bool
    {
        return str_starts_with((string) $this->idempotency_key, self::TEST_KEY_PREFIX);
    }

    /** Who should hear about this call: the campaign owner, or whoever placed the test call. */
    public function ownerId(): ?int
    {
        $id = $this->campaign?->user_id ?? $this->started_by_user_id;

        return $id ? (int) $id : null;
    }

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
