<?php

namespace Tests\Feature\AiCalling;

use App\Http\Controllers\Web\AiCallingWebController;
use App\Models\Audience;
use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\SnLeadList;
use App\Models\SnLeadsCompany;
use App\Models\User;
use App\Models\V2LeadContactOverlay;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceUsageLedger;
use App\V2\Voice\VoiceLeadSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Every list shows a page at a time, and the long parts are fetched when asked for. */
class AiCallingListPagingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('billing.require_entitlement', false);
        config()->set('ai_calling.enabled', true);
        config()->set('ai_calling.retell.api_key', null);
        Http::preventStrayRequests();

        [$this->user, $this->org] = $this->member('Owner');
    }

    /** @return array{User, V2Organization} */
    private function member(string $name): array
    {
        $user = User::factory()->create(['name' => $name]);
        $org = V2Organization::query()->create(['name' => $name, 'slug' => 'o-'.$user->id, 'status' => 'active']);
        V2OrganizationUser::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner', 'capabilities' => ['*'], 'status' => 'active']);
        $user->forceFill(['current_organization_id' => $org->id])->save();

        return [$user, $org];
    }

    /** @return array<string, mixed> */
    private function page(string $url): array
    {
        return $this->actingAs($this->user)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function placedCall(array $values = []): VoiceCallSession
    {
        static $n = 0;
        $n++;

        return VoiceCallSession::query()->create($values + [
            'organization_id' => $this->org->id, 'idempotency_key' => 'paging-'.$n, 'to_number' => '+447700900999', 'status' => 'ended',
        ]);
    }

    public function test_agents_and_campaigns_come_a_page_at_a_time(): void
    {
        $owner = ['user_id' => $this->user->id, 'organization_id' => $this->org->id];
        $agents = AiCallingWebController::PER_PAGE['agents'] + 1;
        for ($i = 1; $i <= $agents; $i++) {
            $agent = VoiceAgent::query()->create($owner + ['name' => "Agent {$i}", 'business_name' => 'ABC', 'status' => 'published']);
        }
        $campaigns = AiCallingWebController::PER_PAGE['campaigns'] + 1;
        for ($i = 1; $i <= $campaigns; $i++) {
            VoiceCampaign::query()->create($owner + ['agent_id' => $agent->id, 'name' => "Campaign {$i}", 'status' => 'draft']);
        }

        $first = $this->page('/ai-calling/agents');
        $this->assertCount($agents - 1, $first['agents']['data']);
        $this->assertSame($agents, $first['agents']['total']);
        // Choosing an agent for a test call still offers all of them.
        $this->assertCount($agents, $first['published']);
        $this->assertSame(['Agent 1'], array_column($this->page('/ai-calling/agents?page=2')['agents']['data'], 'name'));
        $this->actingAs($this->user)->get('/ai-calling/agents?page=9')->assertRedirectContains('page=2');

        $first = $this->page('/ai-calling/campaigns');
        $this->assertCount($campaigns - 1, $first['campaigns']['data']);
        $this->assertSame("Campaign {$campaigns}", $first['campaigns']['data'][0]['name']);
        $this->assertSame(['Campaign 1'], array_column($this->page('/ai-calling/campaigns?page=2')['campaigns']['data'], 'name'));
    }

    public function test_appointments_split_into_upcoming_and_earlier_with_counts_for_all_of_them(): void
    {
        $per = AiCallingWebController::PER_PAGE['appointments'];
        $book = fn (string $name, $at, string $status = 'confirmed') => VoiceAppointment::query()->create([
            'organization_id' => $this->org->id, 'prospect_name' => $name, 'starts_at' => $at, 'status' => $status,
        ]);
        for ($i = 1; $i <= $per + 2; $i++) {
            $book("Soon {$i}", now()->addDays($i), $i === 1 ? 'unconfirmed' : 'confirmed');
        }
        $book('Old', now()->subDays(3));
        $book('Newer old', now()->subDay());

        $props = $this->page('/ai-calling/appointments');
        $this->assertSame('upcoming', $props['when']);
        $this->assertSame(['upcoming' => $per + 2, 'confirmed' => $per + 1, 'earlier' => 2], $props['counts']);
        $this->assertCount($per, $props['appointments']['data']);
        $this->assertSame('Soon 1', $props['appointments']['data'][0]['name']);
        $this->assertCount(2, $this->page('/ai-calling/appointments?page=2')['appointments']['data']);

        $earlier = $this->page('/ai-calling/appointments?when=earlier');
        $this->assertSame(['Newer old', 'Old'], array_column($earlier['appointments']['data'], 'name'));

        // With nothing coming up, the past is shown instead of an empty page.
        VoiceAppointment::query()->where('starts_at', '>', now())->delete();
        $this->assertSame('earlier', $this->page('/ai-calling/appointments')['when']);
        $this->actingAs($this->user)->get('/ai-calling/appointments?when=earlier&page=4')->assertRedirectContains('page=1');
    }

    public function test_a_transcript_is_only_sent_when_that_call_is_opened(): void
    {
        $call = $this->placedCall(['transcript' => "Agent: Hello\nUser: Hi"]);
        $this->placedCall();

        $rows = collect($this->page('/ai-calling/history')['sessions']['data'])->keyBy('id');
        $this->assertTrue($rows[$call->id]['has_transcript']);
        $this->assertArrayNotHasKey('transcript', $rows[$call->id]);
        $this->assertSame(1, $rows->where('has_transcript', false)->count());

        $this->actingAs($this->user)->getJson("/ai-calling/history/{$call->id}/transcript")->assertOk()
            ->assertExactJson(['transcript' => "Agent: Hello\nUser: Hi"]);

        [$stranger] = $this->member('Stranger');
        $this->actingAs($stranger)->getJson("/ai-calling/history/{$call->id}/transcript")->assertNotFound();
    }

    public function test_a_recording_plays_through_the_app_for_its_own_workspace_only(): void
    {
        $url = 'https://recordings.example.test/abc/recording.wav';
        Http::fake([$url => fn ($r) => $r->hasHeader('Range', 'bytes=0-3')
            ? Http::response('RIFF', 206, ['Content-Range' => 'bytes 0-3/8', 'Content-Length' => '4'])
            : Http::response('RIFFWAVE', 200, ['Content-Length' => '8'])]);
        $call = $this->placedCall(['recording_url' => $url]);
        $silent = $this->placedCall();

        $page = $this->page('/ai-calling/history')['sessions']['data'];
        $rows = collect($page)->keyBy('id');
        $this->assertTrue($rows[$call->id]['has_recording']);
        $this->assertFalse($rows[$silent->id]['has_recording']);
        // Where the audio is stored never reaches the browser.
        $this->assertStringNotContainsString('recordings.example.test', (string) json_encode($page));

        $whole = $this->actingAs($this->user)->get("/ai-calling/history/{$call->id}/recording")->assertOk()
            ->assertHeader('Content-Type', 'audio/wav')->assertHeader('Accept-Ranges', 'bytes');
        $this->assertSame('RIFFWAVE', $whole->streamedContent());

        $part = $this->actingAs($this->user)->get("/ai-calling/history/{$call->id}/recording", ['Range' => 'bytes=0-3'])
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/8');
        $this->assertSame('RIFF', $part->streamedContent());

        $this->actingAs($this->user)->get("/ai-calling/history/{$call->id}/recording?download=1")
            ->assertHeader('Content-Disposition', "attachment; filename=\"call-{$call->id}.wav\"");
        $this->actingAs($this->user)->get("/ai-calling/history/{$silent->id}/recording")->assertNotFound();

        [$stranger] = $this->member('Stranger');
        $this->actingAs($stranger)->get("/ai-calling/history/{$call->id}/recording")->assertNotFound();
    }

    public function test_an_expired_recording_address_is_looked_up_again(): void
    {
        config()->set('ai_calling.retell.api_key', 'key_test');
        $old = 'https://recordings.example.test/old.wav';
        $new = 'https://recordings.example.test/new.wav';
        Http::fake([
            $old => Http::response('', 403),
            $new => Http::response('RIFF', 200),
            '*/v2/get-call/call_1' => Http::response(['recording_url' => $new], 200),
            '*/v2/get-call/call_2' => Http::response([], 404),
        ]);
        $call = $this->placedCall(['recording_url' => $old, 'provider_call_id' => 'call_1']);
        $gone = $this->placedCall(['recording_url' => $old, 'provider_call_id' => 'call_2']);

        $this->assertSame('RIFF', $this->actingAs($this->user)->get("/ai-calling/history/{$call->id}/recording")->assertOk()->streamedContent());
        $this->assertSame($new, $call->refresh()->recording_url);
        $this->actingAs($this->user)->get("/ai-calling/history/{$gone->id}/recording")->assertNotFound();
    }

    public function test_credit_activity_comes_a_page_at_a_time(): void
    {
        for ($i = 0; $i <= AiCallingWebController::PER_PAGE['ledger']; $i++) {
            VoiceUsageLedger::query()->create(['organization_id' => $this->org->id, 'type' => 'grant', 'credits' => 1, 'description' => "Row {$i}"]);
        }

        $this->assertCount(AiCallingWebController::PER_PAGE['ledger'], $this->page('/ai-calling/credits')['ledger']['data']);
        $this->assertSame(['Row 0'], array_column($this->page('/ai-calling/credits?page=2')['ledger']['data'], 'description'));
    }

    private function audience(string $id, string $name, int $people, ?string $phonePrefix = '+4477009'): void
    {
        Audience::query()->forceCreate(['user_id' => $this->user->id, 'audience_id' => $id, 'audience_name' => $name]);
        for ($i = 1; $i <= $people; $i++) {
            AudienceList::query()->create([
                'audience_id' => $id, 'con_first_name' => 'Person', 'con_last_name' => (string) $i, 'con_public_identifier' => "{$id}-{$i}",
                'con_phone' => $phonePrefix ? $phonePrefix.str_pad((string) $i, 5, '0', STR_PAD_LEFT) : null,
            ]);
        }
    }

    public function test_lead_lists_come_a_page_at_a_time_with_the_ones_that_have_numbers_first(): void
    {
        $per = VoiceLeadSource::LISTS_PER_PAGE;
        // The oldest list is the only one with a number of its own, the next only has one found later.
        $this->audience('with-phone', 'With phone', 1);
        $this->travel(1)->minutes();
        $this->audience('found-later', 'Found later', 1, null);
        V2LeadContactOverlay::query()->create(['user_id' => $this->user->id, 'linkedin_key' => 'found-later-1', 'phone' => '+14155550133']);
        for ($i = 1; $i <= $per; $i++) {
            $this->travel(1)->minutes();
            $this->audience("empty-{$i}", "Empty {$i}", 0);
        }

        $first = $this->actingAs($this->user)->getJson('/ai-calling/lead-lists')->assertOk()->json();
        $this->assertCount($per, $first['lists']);
        $this->assertTrue($first['more']);
        $this->assertEqualsCanonicalizing(['with-phone', 'found-later'], array_slice(array_column($first['lists'], 'list_id'), 0, 2));
        $this->assertSame([1, 1], array_slice(array_column($first['lists'], 'ready'), 0, 2));

        $second = $this->actingAs($this->user)->getJson('/ai-calling/lead-lists?page=2')->assertOk()->json();
        $this->assertCount(2, $second['lists']);
        $this->assertFalse($second['more']);

        $found = $this->actingAs($this->user)->getJson('/ai-calling/lead-lists?search=with+PHONE')->assertOk()->json();
        $this->assertSame(['with-phone'], array_column($found['lists'], 'list_id'));
    }

    public function test_people_in_a_list_load_in_pages_and_can_be_searched(): void
    {
        $per = VoiceLeadSource::PEOPLE_PER_PAGE;
        $this->audience('big', 'Big', $per + 3);
        $url = '/ai-calling/lead-lists/people?list_id=big&src=aud';

        $first = $this->actingAs($this->user)->getJson($url)->assertOk()->json();
        $this->assertCount($per, $first['people']);
        $this->assertNotNull($first['next']);

        $rest = $this->actingAs($this->user)->getJson($url.'&after='.$first['next'])->assertOk()->json();
        $this->assertCount(3, $rest['people']);
        $this->assertNull($rest['next']);
        $this->assertEmpty(array_intersect(array_column($first['people'], 'id'), array_column($rest['people'], 'id')));

        // Someone who is not on the first page, found by two words of their name.
        $found = $this->actingAs($this->user)->getJson($url.'&search=person+'.($per + 2))->assertOk()->json();
        $this->assertSame(['Person '.($per + 2)], array_column($found['people'], 'name'));

        SnLeadList::query()->forceCreate(['user_id' => $this->user->id, 'name' => 'Navigator', 'list_hash' => 'sn-1']);
        $sam = SnLead::query()->create(['sn_list_id' => 'sn-1', 'first_name' => 'Sam', 'phone' => '+447700900333']);
        SnLead::query()->create(['sn_list_id' => 'sn-1', 'first_name' => 'Kim', 'phone' => '+447700900334']);
        SnLeadsCompany::query()->forceCreate(['sn_lead_id' => $sam->id, 'company_name' => 'Globex']);
        $found = $this->actingAs($this->user)->getJson('/ai-calling/lead-lists/people?list_id=sn-1&src=sn&search=globex')->assertOk()->json();
        $this->assertSame(['Sam'], array_column($found['people'], 'name'));
    }

    public function test_a_whole_list_can_be_added_without_the_people_unticked_from_it(): void
    {
        $this->audience('aud-1', 'Founders', 3);
        $campaign = VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Spring', 'status' => 'draft',
            'agent_id' => VoiceAgent::query()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id, 'name' => 'Sarah', 'business_name' => 'ABC', 'status' => 'published'])->id,
            'phone_number_id' => VoicePhoneNumber::query()->create(['e164' => '+441234567890', 'organization_id' => $this->org->id, 'status' => 'active'])->id,
        ]);
        $second = AudienceList::query()->where('con_last_name', '2')->value('id');

        $this->actingAs($this->user)->post("/ai-calling/campaigns/{$campaign->id}/leads", ['lists' => [
            ['list_id' => 'aud-1', 'src' => 'aud', 'select_all' => true, 'lead_ids' => [], 'excluded_ids' => [$second]],
        ]])->assertSessionHasNoErrors()->assertSessionHas('success', '2 people added.');

        $this->assertSame(
            ['+447700900001', '+447700900003'],
            VoiceCampaignContact::query()->with('contact')->get()->pluck('contact.phone_e164')->sort()->values()->all(),
        );
    }
}
