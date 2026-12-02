<?php

namespace Tests\Feature\V2\Ai;

use App\Models\User;
use App\V2\Ai\Services\PlatformAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NoSearchPlatformGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_for_missing_people_cannot_search_without_a_connected_platform(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(app(PlatformAllocationService::class)->cannotSearchForMissingPeople(
            $user,
            ['state_evaluation' => ['remaining_deficit' => 20]],
        ));
    }

    public function test_nothing_is_blocked_when_enough_people_are_already_saved(): void
    {
        $user = User::factory()->create();

        $this->assertFalse(app(PlatformAllocationService::class)->cannotSearchForMissingPeople(
            $user,
            ['state_evaluation' => ['remaining_deficit' => 0]],
        ));
    }
}
