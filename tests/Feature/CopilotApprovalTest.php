<?php

namespace Tests\Feature;

use App\Jobs\V2\ProactiveInboundReplyJob;
use App\Jobs\V2\ProcessOutboundOutreachJob;
use App\Models\User;
use App\Models\V2AutoResponse;
use App\Models\V2Call;
use App\Models\V2Conversation;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\V2\Ai\Enums\AiAutonomyLevel;
use App\V2\Ai\Services\AiEmployeeSettingsService;
use App\V2\Services\AutoResponseService;
use App\V2\Services\CallOrchestrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class CopilotApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.chatgpt.key', null);
        Bus::fake([ProcessOutboundOutreachJob::class, ProactiveInboundReplyJob::class]);
    }

    public function test_a_reply_waits_for_the_user_when_auto_send_is_off(): void
    {
        [$user, $call] = $this->chat(AiAutonomyLevel::Assisted, autoSend: false);

        app(CallOrchestrationService::class)->handleInboundReply($call, 'Sounds interesting, tell me more', $user);

        $this->travel(2)->days();
        app(CallOrchestrationService::class)->dispatchDue();

        Bus::assertNotDispatched(ProcessOutboundOutreachJob::class);
        $this->assertNotEmpty($call->fresh()->pending_message);
    }

    public function test_copilot_holds_replies_even_when_auto_send_is_on(): void
    {
        [$user, $call] = $this->chat(AiAutonomyLevel::Copilot, autoSend: true);

        app(CallOrchestrationService::class)->handleInboundReply($call, 'Sounds interesting, tell me more', $user);
        app(CallOrchestrationService::class)->regenerateSuggestion($call->fresh(), $user);

        $this->travel(2)->days();
        app(CallOrchestrationService::class)->dispatchDue();

        Bus::assertNotDispatched(ProcessOutboundOutreachJob::class);

        // Pressing Send is the approval.
        $this->assertTrue(app(CallOrchestrationService::class)->sendPendingMessage($call->fresh()));
        Bus::assertDispatched(ProcessOutboundOutreachJob::class);
    }

    public function test_auto_send_still_works_outside_copilot(): void
    {
        [$user, $call] = $this->chat(AiAutonomyLevel::Assisted, autoSend: true);

        app(CallOrchestrationService::class)->handleInboundReply($call, 'Sounds interesting, tell me more', $user);

        Bus::assertDispatched(ProcessOutboundOutreachJob::class);
    }

    public function test_copilot_turns_keyword_auto_replies_off(): void
    {
        [$user, $call] = $this->chat(AiAutonomyLevel::Copilot, autoSend: false);
        V2AutoResponse::query()->create([
            'user_id' => $user->id,
            'organization_id' => $user->current_organization_id,
            'message_type' => 'any',
            'message_body' => 'Thanks, I will be in touch.',
            'enabled' => true,
        ]);

        $sent = app(AutoResponseService::class)->handleInbound(
            V2Conversation::query()->find($call->conversation_id), 'Hello', $user->id, $user->current_organization_id,
        );

        $this->assertFalse($sent);
        Bus::assertNotDispatched(ProcessOutboundOutreachJob::class);
    }

    public function test_choosing_a_goal_does_not_take_a_user_out_of_copilot(): void
    {
        [$user] = $this->chat(AiAutonomyLevel::Copilot, autoSend: false);

        $settings = app(AiEmployeeSettingsService::class)
            ->configureWorkspaceForGoal($user, $user->current_organization_id, 'book_meetings');

        $this->assertSame(AiAutonomyLevel::Copilot->value, $settings->autonomy_level);
    }

    /** @return array{User, V2Call} */
    private function chat(AiAutonomyLevel $level, bool $autoSend): array
    {
        $user = User::factory()->create();
        $organization = V2Organization::query()->create(['name' => 'Acme', 'slug' => 'acme-'.$user->id]);
        V2OrganizationUser::query()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'status' => 'active',
        ]);
        $user->forceFill(['current_organization_id' => $organization->id])->save();

        app(AiEmployeeSettingsService::class)->updateForUser($user, $organization->id, ['autonomy_level' => $level->value]);

        $conversation = V2Conversation::query()->create([
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'provider' => 'linkedin',
            'provider_chat_id' => 'chat-1',
        ]);
        $call = V2Call::query()->create([
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'prospect_name' => 'Pat',
            'status' => 'engaged',
            'meta' => ['auto_send_suggestions' => $autoSend],
        ]);

        return [$user, $call];
    }
}
