<?php

namespace App\Ai\Tools;

use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use App\V2\Ai\Enums\AiToolPermission;
use App\V2\Services\EntitlementService;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceCampaignService;
use App\V2\Voice\VoiceContactImporter;
use App\V2\Voice\VoiceLeadSource;
use App\V2\Voice\VoiceNumberPicker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Ai\Tools\Request;
use Stringable;

/** Sets a calling campaign up, or adds people to one. It never places a call itself: starting is a separate step. */
class CreateAiCallingCampaignTool extends GatedTool
{
    private const OBJECTIVES = ['lead_qualification', 'appointment_booking', 'follow_up', 'event_registration'];

    public function toolName(): string
    {
        return 'create_ai_calling_campaign';
    }

    public function permission(): AiToolPermission
    {
        return AiToolPermission::Prepare;
    }

    public function description(): Stringable|string
    {
        return 'Set up AI phone calls: create a draft AI Calling campaign with the people to call, or add people to an existing one (campaign_id). Choose people with ONE of: people (names the user mentioned, e.g. "call John"), lead_list, or everyone_with_a_number. Use this, not draft_campaign_plan, when they want the AI to phone someone. Then use start_ai_calling_campaign. If it returns "need", ask the user to choose from the options given; never guess.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->integer()->nullable()->description('Add people to this existing campaign instead of creating one'),
            'name' => $schema->string()->nullable()->description('Campaign name; make a short one yourself if the user gave none'),
            'objective' => $schema->string()->nullable()->enum(self::OBJECTIVES)->description('What the calls are for'),
            'agent' => $schema->string()->nullable()->description('Voice agent name; only needed when there is more than one'),
            'phone_number' => $schema->string()->nullable()->description('Number to call from; only needed when there is more than one'),
            'people' => $schema->array()->items($schema->string())->nullable()->description('Names of specific people in their lead lists'),
            'lead_list' => $schema->string()->nullable()->description('Name of the lead list holding the people to call'),
            'everyone_with_a_number' => $schema->boolean()->nullable()->description('Every lead with a phone number, across all lists'),
            'timezone' => $schema->string()->nullable()->description('IANA time zone for calling hours, e.g. Europe/London'),
        ];
    }

    protected function run(Request $request): array
    {
        $user = $this->context->user;
        $orgId = (int) $this->context->organizationId;

        if (! app(EntitlementService::class)->canAccessAiCalling($user)) {
            return ['created' => false, 'message' => 'AI Calling is an add-on that is not enabled for this account.'];
        }

        $campaign = null;
        if (! empty($request['campaign_id'])) {
            $campaign = VoiceCampaign::query()->where('organization_id', $orgId)->find((int) $request['campaign_id']);
            if (! $campaign) {
                return ['created' => false, 'message' => 'Campaign not found.'];
            }
        }

        // People are chosen before anything is saved, so a wrong name does not leave an empty campaign behind.
        $people = $this->people($request);
        if (isset($people['created'])) {
            return $people;
        }

        if ($campaign) {
            if ($people === []) {
                return ['created' => false, 'need' => 'people', 'message' => 'Who should be added?'];
            }
        } else {
            $campaign = $this->newCampaign($request);
            if (is_array($campaign)) {
                return $campaign;
            }
        }

        $added = ['added' => 0, 'already' => 0, 'blocked' => 0];
        if ($people !== []) {
            $imported = app(VoiceContactImporter::class)->import($user->id, $orgId, $people['rows'], 'leads:campaign-'.$campaign->id);
            $added = app(VoiceCampaignService::class)->addPeople($campaign, $imported['contact_ids']);
            app(VoiceAudit::class)->user($user, $orgId, 'leads_added', "Added people from lead lists to {$campaign->name}", 'voice_campaign', $campaign->id, $added);
        }

        $onList = $campaign->campaignContacts()->count();

        return [
            'created' => true,
            'campaign' => ['id' => $campaign->id, 'name' => $campaign->name, 'status' => $campaign->status, 'url' => url('/ai-calling/campaigns')],
            'calling_from' => $campaign->phoneNumber?->e164 ?? 'a shared calling number chosen for each person',
            'agent' => $campaign->agent?->name,
            'people_added' => $added['added'],
            'already_on_it' => $added['already'],
            'asked_not_to_be_called' => $added['blocked'],
            'without_country_code' => $people['no_code'] ?? 0,
            'calling_hours' => "{$campaign->calling_hours_start}-{$campaign->calling_hours_end} on weekdays, {$campaign->timezone}",
            'message' => match (true) {
                $onList === 0 => 'Draft created with nobody on it. Add people before starting.',
                $campaign->status === 'running' => 'Added. The campaign is already running, so they will be called.',
                default => 'Ready, no calls yet. If the user asked for the calls to be made, call start_ai_calling_campaign now.',
            },
        ];
    }

    /** @return array<string, mixed> empty when nobody was named; a "created" key when it cannot go on */
    private function people(Request $request): array
    {
        $userId = $this->context->user->id;
        $source = app(VoiceLeadSource::class);
        $names = array_values(array_filter(array_map(fn ($n) => trim((string) $n), (array) ($request['people'] ?? []))));
        $listName = trim((string) ($request['lead_list'] ?? ''));

        if ($names !== []) {
            $rows = [];
            foreach ($names as $name) {
                $found = $source->find($userId, $name);
                $exact = array_values(array_filter($found, fn (array $p) => mb_strtolower((string) $p['name']) === mb_strtolower($name)));
                $found = count($exact) === 1 ? $exact : $found;

                if ($found === []) {
                    return ['created' => false, 'message' => "Nobody called {$name} with a phone number (including country code) is in your lead lists."];
                }
                if (count($found) > 1) {
                    return [
                        'created' => false,
                        'need' => 'person',
                        'options' => array_map(fn (array $p) => trim($p['name'].($p['company'] ? ", {$p['company']}" : '')).' ('.$p['phone'].')', $found),
                        'message' => "More than one match for {$name}. Ask which one, then pass the full name or the number.",
                    ];
                }
                $rows[] = $found[0];
            }

            return ['rows' => $rows, 'no_code' => 0];
        }

        if ($listName !== '') {
            $lists = collect($source->lists($userId, $listName)['lists']);
            $exact = $lists->filter(fn (array $l) => mb_strtolower($l['name']) === mb_strtolower($listName));
            $lists = $exact->count() === 1 ? $exact->values() : $lists;

            if ($lists->count() !== 1) {
                $options = $lists->isEmpty() ? collect($source->lists($userId)['lists']) : $lists;

                return $this->need('lead_list', $options->pluck('name')->take(15)->all(), 'There are no lead lists yet.');
            }
            $choices = [['list_id' => $lists[0]['list_id'], 'src' => $lists[0]['src'], 'select_all' => true]];
        } elseif (! empty($request['everyone_with_a_number'])) {
            $choices = $source->everything($userId);
        } else {
            return [];
        }

        $people = $source->selected($userId, $choices);

        if ($people['rows'] === []) {
            return ['created' => false, 'message' => 'Nobody there has a phone number with a country code, so nobody can be called.'];
        }
        if (count($people['rows']) > VoiceLeadSource::MAX_PER_ADD) {
            return ['created' => false, 'message' => 'That is more than '.number_format(VoiceLeadSource::MAX_PER_ADD).' people. Pick one lead list instead.'];
        }

        return $people;
    }

    /** @return VoiceCampaign|array<string, mixed> the campaign, or what is still needed */
    private function newCampaign(Request $request): VoiceCampaign|array
    {
        $user = $this->context->user;
        $orgId = (int) $this->context->organizationId;

        $agent = $this->pick(
            VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->get(),
            'name',
            (string) ($request['agent'] ?? ''),
        );
        if (! $agent instanceof VoiceAgent) {
            return $this->need('agent', $agent, 'There is no published voice agent yet. Offer to set one up with setup_ai_voice_agent.');
        }

        // With shared numbers every campaign calls from the platform's numbers, so nothing is chosen.
        $shared = app(VoiceNumberPicker::class)->shared();
        $number = $shared ? null : $this->pick(
            VoicePhoneNumber::query()->ownedBy($orgId)->where('status', 'active')->get(),
            'e164',
            (string) ($request['phone_number'] ?? ''),
        );
        if ($shared && ! VoicePhoneNumber::query()->shared()->where('status', 'active')->exists()) {
            return ['created' => false, 'message' => 'No calling number is set up yet. Tell the user to contact support.'];
        }
        if (! $shared && ! $number instanceof VoicePhoneNumber) {
            return $this->need('phone_number', $number, 'The user needs a phone number first. They add one in AI Calling: '.url('/ai-calling'));
        }

        $timezone = trim((string) ($request['timezone'] ?? '')) ?: (string) $user->timezone;
        // UTC is the unset default, so only accept it when it was asked for.
        if (! in_array($timezone, timezone_identifiers_list(), true) || ($timezone === 'UTC' && empty($request['timezone']))) {
            return ['created' => false, 'need' => 'timezone', 'message' => 'Which time zone should the calling hours follow?'];
        }

        $name = mb_substr(trim((string) ($request['name'] ?? '')), 0, 150);
        $objective = (string) ($request['objective'] ?? '');
        if ($name === '' || ! in_array($objective, self::OBJECTIVES, true)) {
            return ['created' => false, 'need' => 'name_and_objective', 'options' => self::OBJECTIVES, 'message' => 'A campaign needs a name and a goal.'];
        }

        $campaign = VoiceCampaign::query()->create(config('ai_calling.defaults') + [
            'name' => $name,
            'objective' => $objective,
            'agent_id' => $agent->id,
            'phone_number_id' => $number?->id,
            'timezone' => $timezone,
            'user_id' => $user->id,
            'organization_id' => $orgId,
            'status' => 'draft',
        ]);
        app(VoiceAudit::class)->user($user, $orgId, 'campaign_created', "Soci created campaign {$campaign->name}", 'voice_campaign', $campaign->id);

        return $campaign;
    }

    /** The one record meant, or the list of names to choose from. */
    private function pick(Collection $records, string $column, string $wanted): mixed
    {
        $wanted = mb_strtolower(trim($wanted));
        $matches = $wanted === '' ? $records : $records->filter(fn ($r) => str_contains(mb_strtolower((string) $r->{$column}), $wanted));

        return $matches->count() === 1 ? $matches->first() : $records->pluck($column)->all();
    }

    /** @param  list<string>  $options */
    private function need(string $what, array $options, string $whenNone): array
    {
        return $options === []
            ? ['created' => false, 'message' => $whenNone]
            : ['created' => false, 'need' => $what, 'options' => $options, 'message' => 'Ask the user which one to use.'];
    }
}
