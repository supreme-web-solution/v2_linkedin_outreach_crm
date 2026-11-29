<?php

namespace App\Models;

use App\Models\Concerns\StoresDatesInAppTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoiceAppointment extends Model
{
    use StoresDatesInAppTimezone;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(VoiceCallSession::class, 'call_session_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(VoiceContact::class, 'contact_id');
    }
}
