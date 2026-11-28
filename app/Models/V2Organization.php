<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class V2Organization extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'status',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'v2_organization_user', 'organization_id', 'user_id')
            ->withPivot(['role', 'capabilities', 'status'])
            ->withTimestamps();
    }

    public function activeUsers(): BelongsToMany
    {
        return $this->users()->wherePivot('status', 'active');
    }

    /** Workspaces whose name, or an active member's email, contains the term. */
    public function scopeMatchingNameOrEmail(Builder $query, string $term): void
    {
        if ($term === '') {
            return;
        }

        $query->where(fn (Builder $match) => $match
            ->where('name', 'like', "%{$term}%")
            ->orWhereHas('activeUsers', fn (Builder $users) => $users->where('email', 'like', "%{$term}%")));
    }

    /**
     * Active members' emails: any matching the search term first, then the owner's.
     *
     * @return list<string>
     */
    public function memberEmails(string $term = ''): array
    {
        return $this->activeUsers
            ->sortBy(fn (User $user) => [
                $term !== '' && stripos($user->email, $term) !== false ? 0 : 1,
                $user->pivot->role === 'owner' ? 0 : 1,
                $user->email,
            ])
            ->pluck('email')
            ->values()
            ->all();
    }
}
