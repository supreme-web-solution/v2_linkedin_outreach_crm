<?php

namespace Tests\Feature\V2\Ai;

use App\V2\Ai\Services\SemanticTurnPlanNormalizer;
use App\V2\Ai\Services\TurnPlanContext;
use App\V2\Ai\Services\UserTurnIntentService;
use App\V2\Ai\Support\TurnMeaning;
use Tests\TestCase;

/**
 * Tools act on what the planner understood, whatever words the person used.
 * Keyword checks only decide when the planner did not run.
 */
class TurnMeaningTest extends TestCase
{
    protected function tearDown(): void
    {
        app(TurnPlanContext::class)->clear();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function understood(array $overrides, string $message): void
    {
        $semantic = array_merge([
            'user_objective' => 'discover_prospects',
            'target_entity' => 'prospects',
            'target_segment' => 'startup founders',
            'quantity' => null,
            'new_only' => false,
            'exclude_previously_contacted' => false,
            'decision_maker_required' => false,
            'preferred_channel' => null,
            'preferred_channels' => [],
            'channel_scope' => 'unspecified',
            'geography' => 'Texas',
            'schedule_hint' => null,
            'data_preference' => 'unspecified',
            'execution_mode' => 'find_and_save',
            'prepare_only' => false,
            'send_requested' => false,
            'delete_requested' => false,
            'cold_one_shot' => false,
            'recipient_correction' => false,
            'message_correction' => false,
            'offer_override' => null,
            'inbox_reply' => false,
            'audience_intent' => 'unspecified',
            'audience_ref' => null,
            'requires_clarification' => false,
            'clarification_reason' => null,
            'ambiguous_referent' => null,
            'handoff_brief' => null,
            'handoff_query' => 'startup founders in Texas',
            'confidence' => 0.95,
        ], $overrides);

        $plan = app(SemanticTurnPlanNormalizer::class)->toEnforcementPlan($semantic, $message);
        $plan['semantic_source'] = 'llm';
        $plan['planning_degraded'] = false;
        app(TurnPlanContext::class)->set($plan);
    }

    private function meaning(): TurnMeaning
    {
        return app(TurnMeaning::class);
    }

    public function test_find_and_reach_out_is_outreach_however_it_is_worded(): void
    {
        $phrasings = [
            'I sell video editing services to startup founders in Texas. Find them and start reaching out.',
            'Find founders in Texas and get conversations going',
            'Find founders in Texas and pitch them',
            'Find founders in Texas and connect with them on LinkedIn',
            'Find founders in Texas and send them a note',
        ];

        foreach ($phrasings as $message) {
            // The keyword check misses these phrasings…
            $this->assertFalse(app(UserTurnIntentService::class)->isOutreachCommand($message), $message);

            // …but the planner understood outreach, so the tools must start it.
            $this->understood([
                'execution_mode' => 'send_outreach',
                'send_requested' => true,
                'audience_intent' => 'discover',
                'data_preference' => 'discover_new',
            ], $message);

            $this->assertTrue($this->meaning()->wantsOutreach($message), $message);
            $this->assertFalse($this->meaning()->discoveryOnly($message), $message);
            $this->assertFalse($this->meaning()->setupOnly($message), $message);
        }
    }

    public function test_find_only_does_not_start_outreach_even_if_words_sound_like_it(): void
    {
        // "Outreach" appears, but the person asked only to build the list.
        $message = 'Build me an outreach list of Texas founders, just save them for now';
        $this->assertTrue(app(UserTurnIntentService::class)->isOutreachCommand($message));

        $this->understood(['execution_mode' => 'find_and_save', 'audience_intent' => 'discover'], $message);

        $this->assertFalse($this->meaning()->wantsOutreach($message));
        $this->assertTrue($this->meaning()->discoveryOnly($message));
    }

    public function test_prepare_without_sending_stages_for_review(): void
    {
        $message = 'Line up outreach to Texas founders, I will look before anything goes out';
        $this->understood([
            'user_objective' => 'prepare_outreach',
            'execution_mode' => 'prepare_outreach',
            'prepare_only' => true,
            'audience_intent' => 'discover',
        ], $message);

        $this->assertTrue($this->meaning()->wantsOutreach($message));
        $this->assertTrue($this->meaning()->setupOnly($message));
        $this->assertTrue($this->meaning()->draftOnly($message));
    }

    public function test_new_people_are_found_without_the_word_new(): void
    {
        $message = 'Find startup founders in Texas';
        $this->assertFalse(app(UserTurnIntentService::class)->wantsFreshProspectPull($message));

        $this->understood(['audience_intent' => 'discover', 'data_preference' => 'discover_new'], $message);

        $this->assertTrue($this->meaning()->wantsFreshPeople($message));
    }

    public function test_saved_people_are_reused_when_that_is_what_was_meant(): void
    {
        $message = 'Message the founders list I already have';
        $this->understood([
            'user_objective' => 'execute_outreach',
            'execution_mode' => 'send_outreach',
            'send_requested' => true,
            'audience_intent' => 'reuse_any',
            'data_preference' => 'reuse_existing_first',
        ], $message);

        $this->assertFalse($this->meaning()->wantsFreshPeople($message));
        $this->assertTrue($this->meaning()->wantsOutreach($message));
    }

    public function test_a_status_question_is_informational(): void
    {
        $this->understood(['user_objective' => 'report_state', 'execution_mode' => 'read_only'], 'how many replies did we get');

        $this->assertTrue($this->meaning()->informational('how many replies did we get'));
        $this->assertFalse($this->meaning()->wantsOutreach('how many replies did we get'));
    }

    public function test_requested_count_comes_from_the_planner(): void
    {
        $this->understood(['quantity' => 30, 'audience_intent' => 'discover'], 'thirty founders please');

        $this->assertSame(30, $this->meaning()->requestedCount());
    }

    public function test_keyword_checks_decide_only_when_the_planner_did_not_run(): void
    {
        app(TurnPlanContext::class)->clear();

        $this->assertFalse($this->meaning()->understood());
        $this->assertTrue($this->meaning()->wantsOutreach('Find founders and reach out to them'));
        $this->assertFalse($this->meaning()->wantsOutreach('Find founders in Texas'));
    }

    public function test_a_fallback_plan_counts_as_not_understood(): void
    {
        app(TurnPlanContext::class)->set([
            'required_outcome' => 'find_only',
            'semantic_source' => 'regex',
            'planning_degraded' => true,
        ]);

        $this->assertFalse($this->meaning()->understood());
        $this->assertTrue($this->meaning()->wantsOutreach('Find founders and reach out to them'));
    }

    public function test_only_plain_status_questions_are_swapped_for_a_status_brief(): void
    {
        $keywords = app(UserTurnIntentService::class);

        foreach (['status', 'How are things', 'give me an update', 'what is going on with my campaigns'] as $message) {
            $this->assertTrue($keywords->isPlainStatusQuestion($message), $message);
        }

        foreach (['I need customers, start now', 'catch me up and then start the Lagos campaign', 'Find 20 leads in Lagos and start outreach'] as $message) {
            $this->assertFalse($keywords->isPlainStatusQuestion($message), $message);
        }
    }
}
