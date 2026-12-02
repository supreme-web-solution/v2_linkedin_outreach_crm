<?php

namespace App\V2\Services;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use Illuminate\Support\Str;

class UserBootstrapService
{
    public function ensurePersonalOrganization(User $user): V2Organization
    {
        $organization = null;

        if ($user->current_organization_id) {
            $organization = V2Organization::query()->find($user->current_organization_id);
        }

        // Already belongs to a workspace (for instance a team member whose current one was lost): use it.
        if (! $organization) {
            $membership = V2OrganizationUser::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereHas('organization')
                ->orderByRaw("case when role = 'owner' then 0 else 1 end")
                ->orderBy('id')
                ->first();
            $existing = $membership ? V2Organization::query()->find($membership->organization_id) : null;

            if ($existing) {
                // Only point them at it: their role there stays as it is.
                $user->forceFill(['current_organization_id' => $existing->id])->save();

                return $existing;
            }
        }

        if (! $organization) {
            $slugBase = Str::slug($user->name ?: explode('@', $user->email)[0]).'-'.$user->id;

            $organization = V2Organization::query()->firstOrCreate(
                ['slug' => $slugBase],
                [
                    'name' => ($user->name ?: 'User').' Workspace',
                    'status' => 'active',
                ]
            );
        }

        $capabilities = app(EntitlementService::class)->orgCapabilitiesFor($user);

        V2OrganizationUser::query()->updateOrCreate(
            [
                'organization_id' => $organization->id,
                'user_id' => $user->id,
            ],
            [
                'role' => 'owner',
                'capabilities' => $capabilities,
                'status' => 'active',
            ]
        );

        if ((int) $user->current_organization_id !== (int) $organization->id) {
            $user->forceFill(['current_organization_id' => $organization->id])->save();
        }

        return $organization;
    }
}
