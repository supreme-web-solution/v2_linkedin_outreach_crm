<?php

namespace Tests\Feature\Web;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\V2\Services\UserBootstrapService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EveryAccountHasAWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_account_without_a_workspace_gets_one_on_its_first_page(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace', 'current_organization_id' => null]);

        $this->actingAs($user)->get('/dashboard')->assertOk();

        $user->refresh();
        $this->assertNotNull($user->current_organization_id);
        $this->assertSame('Ada Lovelace Workspace', V2Organization::query()->find($user->current_organization_id)->name);
        $this->assertSame('owner', V2OrganizationUser::query()->where('user_id', $user->id)->value('role'));
    }

    public function test_the_dashboard_shows_no_missing_workspace_notice(): void
    {
        $user = User::factory()->create(['current_organization_id' => null]);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('hasOrg', true));
    }

    public function test_an_account_that_already_has_one_keeps_it(): void
    {
        $user = User::factory()->create();
        $first = app(UserBootstrapService::class)->ensurePersonalOrganization($user);

        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();

        $this->assertSame($first->id, $user->fresh()->current_organization_id);
        $this->assertSame(1, V2Organization::query()->count());
    }

    public function test_a_workspace_that_was_deleted_is_replaced(): void
    {
        $user = User::factory()->create(['current_organization_id' => 9999]);

        $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->assertNotSame(9999, $user->fresh()->current_organization_id);
        $this->assertNotNull(V2Organization::query()->find($user->fresh()->current_organization_id));
    }

    public function test_a_team_member_is_pointed_at_their_team_and_not_made_an_owner(): void
    {
        $owner = User::factory()->create();
        $team = app(UserBootstrapService::class)->ensurePersonalOrganization($owner);
        $member = User::factory()->create(['current_organization_id' => null]);
        V2OrganizationUser::query()->create(['organization_id' => $team->id, 'user_id' => $member->id, 'role' => 'member', 'status' => 'active']);

        $this->actingAs($member)->get('/dashboard')->assertOk();

        $this->assertSame($team->id, $member->fresh()->current_organization_id);
        $this->assertSame('member', V2OrganizationUser::query()->where('user_id', $member->id)->value('role'));
        $this->assertSame(1, V2Organization::query()->count());
    }

    public function test_the_seeded_accounts_have_a_workspace(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach (['admin@gmail.com', 'test@example.com'] as $email) {
            $this->assertNotNull(User::query()->where('email', $email)->value('current_organization_id'), $email);
        }
    }

    public function test_the_backfill_gives_older_accounts_a_workspace(): void
    {
        $without = User::factory()->count(2)->create(['current_organization_id' => null]);
        $with = User::factory()->create();
        app(UserBootstrapService::class)->ensurePersonalOrganization($with);
        $before = $with->fresh()->current_organization_id;

        (require database_path('migrations/2026_12_02_100000_give_every_user_a_workspace.php'))->up();

        foreach ($without as $user) {
            $this->assertNotNull($user->fresh()->current_organization_id);
        }
        $this->assertSame($before, $with->fresh()->current_organization_id);
    }
}
