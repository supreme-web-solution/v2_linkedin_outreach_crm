<?php

use App\Models\User;
use App\V2\Services\UserBootstrapService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Accounts made outside the sign-up form (seeders, console, older accounts) have no workspace,
 * which left the app half-working until the browser extension created one. Give them one now.
 * New accounts get theirs when they sign up, and any signed-in account without one gets it on its next page.
 */
return new class extends Migration
{
    public function up(): void
    {
        $bootstrap = app(UserBootstrapService::class);

        User::query()
            ->where(fn ($q) => $q->whereNull('current_organization_id')
                ->orWhereNotIn('current_organization_id', DB::table('v2_organizations')->select('id')))
            ->chunkById(100, function ($users) use ($bootstrap) {
                foreach ($users as $user) {
                    try {
                        $bootstrap->ensurePersonalOrganization($user);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
    }

    public function down(): void
    {
        // Workspaces are not removed.
    }
};
