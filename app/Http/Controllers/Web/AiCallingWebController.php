<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\Models\VoiceUsageLedger;
use App\V2\Services\UserBootstrapService;
use App\V2\Voice\NumberSetupException;
use App\V2\Voice\RecentPurchaseException;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceAgentTemplates;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceCallSync;
use App\V2\Voice\VoiceCampaignService;
use App\V2\Voice\VoiceContactImporter;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceLeadSource;
use App\V2\Voice\VoiceNumberPicker;
use App\V2\Voice\VoiceNumberService;
use App\V2\Voice\VoiceProviderInterface;
use App\V2\Voice\VoiceRecording;
use App\V2\Voice\VoiceTestCall;
use App\V2\Voice\VoiceTestCallException;
use App\V2\Voice\VoiceTracking;
use App\V2\Voice\ZernioVoiceClient;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\V2\Outreach\OutreachSpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

// Imported by name: a server extension can define its own global defer(), which kills the request.
use function Illuminate\Support\defer;

class AiCallingWebController extends Controller
{
    /** How many rows each list shows at a time, so pages stay quick however much there is. */
    private const SHARED_NUMBERS_MESSAGE = 'Calling numbers are provided for you, so there is nothing to set up here.';

    public const PER_PAGE = ['agents' => 12, 'campaigns' => 10, 'appointments' => 20, 'history' => 25, 'ledger' => 20, 'activity' => 30];

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();
        // Accounts created outside sign-up (seeded, imported) may not have a workspace yet: create it instead of blocking.
        if (! $user->current_organization_id) {
            app(UserBootstrapService::class)->ensurePersonalOrganization($user);
        }

        return $user;
    }

    private function audit(string $action, string $summary, ?string $entityType = null, ?int $entityId = null, array $meta = [], string $severity = 'info'): void
    {
        app(VoiceAudit::class)->user(auth()->user(), $this->orgId(), $action, $summary, $entityType, $entityId, $meta, $severity);
    }

    private function orgId(): int
    {
        return (int) $this->user()->current_organization_id;
    }

    public function index(VoiceCredits $credits, VoiceProviderInterface $provider, ZernioVoiceClient $zernio): Response
    {
        $orgId = $this->orgId();
        $sessions = VoiceCallSession::query()->where('organization_id', $orgId);

        $count = fn (string $outcome) => (clone $sessions)->where('outcome', $outcome)->count();

        return Inertia::render('crm/AiCalling/Index', [
            'usage' => $credits->summary($orgId),
            'kill_switch' => (bool) VoiceSetting::query()->where('organization_id', $orgId)->value('kill_switch') || (bool) config('ai_calling.kill_switch'),
            'recording_enabled' => (bool) VoiceSetting::query()->where('organization_id', $orgId)->value('recording_enabled'),
            'call_emails' => (bool) $this->user()->ai_call_emails,
            'health' => [
                'last_event_at' => app(VoiceTracking::class)->lastProviderEventAt(),
            ],
            'stats' => [
                'attempted' => (clone $sessions)->countsAsCall()->count(),
                'answered' => (clone $sessions)->where('duration_seconds', '>', 0)->count(),
                'interested' => $count('interested') + $count('appointment_requested') + $count('appointment_booked'),
                'appointments' => VoiceAppointment::query()->where('organization_id', $orgId)->where('status', 'confirmed')->count(),
                'opt_outs' => $count('opted_out'),
                'in_progress' => (clone $sessions)->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->count(),
            ],
            'setup' => [
                'ready' => $provider->configured() && $zernio->configured(),
                'campaigns' => VoiceCampaign::query()->where('organization_id', $orgId)->count(),
                'numbers' => VoicePhoneNumber::query()->availableTo($orgId)->where('status', 'active')->count(),
                'agents' => VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->count(),
                'credits' => $credits->unlimited($orgId) || $credits->balance($orgId) > 0,
            ],
            'numbers' => VoicePhoneNumber::query()->availableTo($orgId)->latest()->get(['id', 'e164', 'label', 'status', 'forward_to']),
            // The platform owner runs the numbers: nothing to buy or connect here.
            'shared_numbers' => app(VoiceNumberPicker::class)->shared(),
            'callback_number' => VoiceSetting::query()->where('organization_id', $orgId)->value('callback_number'),
            'daily_allowance' => app(\App\V2\Voice\VoiceComplianceGate::class)->dailyAllowance($orgId, $this->user()->timezone ?: 'UTC'),
            // Numbers this workspace had before shared numbers were turned on: idle, and can be removed.
            'own_numbers' => app(VoiceNumberPicker::class)->shared()
                ? VoicePhoneNumber::query()->ownedBy($orgId)->latest()->get(['id', 'e164', 'label', 'status', 'forward_to'])
                : [],
        ]);
    }

    public function credits(VoiceCredits $credits): Response
    {
        $orgId = $this->orgId();

        return Inertia::render('crm/AiCalling/Credits', [
            'usage' => $credits->summary($orgId),
            'ledger' => VoiceUsageLedger::query()->where('organization_id', $orgId)->latest('id')
                ->paginate(self::PER_PAGE['ledger'], ['id', 'type', 'credits', 'description', 'created_at'])
                ->through(fn ($r) => ['id' => $r->id, 'type' => $r->type, 'credits' => (float) $r->credits, 'description' => $r->description, 'at' => $r->created_at?->toIso8601String()]),
            'rates' => [
                'credit_value_cents' => (float) config('ai_calling.billing.credit_value_cents'),
                'low_balance' => (float) config('ai_calling.billing.low_balance_credits'),
                'approx_credits_per_minute' => round(((float) config('ai_calling.billing.estimated_carrier_cents_per_minute') + 7) * (float) config('ai_calling.billing.markup') / max(0.01, (float) config('ai_calling.billing.credit_value_cents')), 1),
            ],
            'purchase_url' => config('ai_calling.billing.purchase_url'),
            'support_email' => config('ai_calling.billing.support_email'),
        ]);
    }

    public function agents(VoiceProviderInterface $provider): Response|RedirectResponse
    {
        $orgId = $this->orgId();
        $agents = $this->agentQuery()
            ->with(['latestVersion', 'campaigns' => fn ($q) => $q->whereIn('status', VoiceAgent::BLOCKING_CAMPAIGN_STATUSES)->select(['id', 'agent_id', 'name'])])
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE['agents']);
        // Deleting the only agent on the last page must not leave an empty page behind.
        if ($agents->isEmpty() && $agents->currentPage() > 1) {
            return redirect($agents->url($agents->lastPage()));
        }

        $voices = ['choices' => [], 'default_sample' => null];
        if ($provider->configured()) {
            try {
                $voices = cache()->remember('ai_calling.voices', 3600, function () use ($provider) {
                    $all = collect($provider->listVoices());

                    return [
                        // The provider list repeats names across engines; show each voice once.
                        'choices' => $all->unique(fn (array $v) => mb_strtolower($v['name'].'|'.$v['gender'].'|'.$v['accent']))
                            ->take(60)->values()->all(),
                        'default_sample' => data_get($all->firstWhere('id', config('ai_calling.retell.default_voice_id')), 'preview'),
                    ];
                });
            } catch (Throwable) {
                // The page still works: agents get the default voice.
            }
        }

        return Inertia::render('crm/AiCalling/Agents', [
            // Live agents keep using their published version until they are published again.
            'agents' => $agents->through(fn (VoiceAgent $a) => $a->makeHidden('latestVersion')->toArray() + ['unpublished_changes' => $a->hasUnpublishedChanges()]),
            // Every live agent by name, for choosing one in the test call window.
            'published' => $this->agentQuery()->where('status', 'published')->latest()->get(['id', 'name', 'template']),
            'templates' => VoiceAgentTemplates::all(),
            'voices' => $voices['choices'],
            'default_voice_sample' => $voices['default_sample'],
            'numbers' => $this->activeNumbers(),
        ]);
    }

    public function storeAgent(Request $request): RedirectResponse
    {
        $user = $this->user();
        $data = $this->validateAgent($request);
        $tpl = VoiceAgentTemplates::get($data['template']);

        $created = VoiceAgent::query()->create(array_merge($data, [
            'user_id' => $user->id,
            'organization_id' => $user->current_organization_id,
            'objective' => ($data['objective'] ?? null) ?: $tpl['objective'],
            'opening_line' => ($data['opening_line'] ?? null) ?: $tpl['opening_line'],
            'qualification_questions' => $data['qualification_questions'] ?: $tpl['questions'],
            'status' => 'draft',
        ]));

        $this->audit('agent_created', "Created agent {$created->name}", 'voice_agent', $created->id, ['template' => $created->template]);

        // The newest agent is on the first page.
        return redirect()->route('ai-calling.agents')->with('success', 'Agent created. Publish it to make it ready for campaigns.');
    }

    public function updateAgent(Request $request, int $id): RedirectResponse
    {
        $agent = $this->agentQuery()->findOrFail($id);
        $data = $this->validateAgent($request);
        $tpl = VoiceAgentTemplates::get($data['template']);
        // Clearing the goal or opening line means "use the standard one", as when creating.
        $agent->fill(array_merge($data, [
            'objective' => ($data['objective'] ?? null) ?: $tpl['objective'],
            'opening_line' => ($data['opening_line'] ?? null) ?: $tpl['opening_line'],
        ]))->save();

        $this->audit('agent_updated', "Edited agent {$agent->name} (draft, not live until published)", 'voice_agent', $agent->id);

        // Edits do not affect live calls until republished (new immutable version).
        return back()->with('success', 'Agent saved. Publish to apply changes to new calls.');
    }

    /** Removes the agent from the app. Its past calls and finished campaigns stay in the history. */
    public function destroyAgent(int $id): RedirectResponse
    {
        $agent = $this->agentQuery()->findOrFail($id);

        $campaign = $agent->campaigns()->whereIn('status', VoiceAgent::BLOCKING_CAMPAIGN_STATUSES)->first();
        if ($campaign) {
            return back()->with('error', "{$agent->name} is used by the campaign \"{$campaign->name}\". Stop that campaign first, then delete the agent.");
        }

        $agent->forceFill(['status' => VoiceAgent::STATUS_DELETED])->save();
        $this->audit('agent_deleted', "Deleted agent {$agent->name}", 'voice_agent', $agent->id, [], 'warning');

        return back()->with('success', 'Agent deleted.');
    }

    public function publishAgent(int $id, VoiceAgentService $service): RedirectResponse
    {
        $agent = $this->agentQuery()->findOrFail($id);

        try {
            $agent = $service->publish($agent);
        } catch (Throwable $e) {
            report($e);

            $this->audit('agent_publish_failed', "Publishing {$agent->name} failed", 'voice_agent', $agent->id, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');

            return back()->with('error', 'We could not publish this agent right now. Please try again in a moment. If it keeps happening, contact support.');
        }

        $this->audit('agent_published', "Published {$agent->name} as version {$agent->version}", 'voice_agent', $agent->id, ['version' => $agent->version]);

        return back()->with('success', "Agent published (version {$agent->version}).");
    }

    private function activeNumbers(): Collection
    {
        return VoicePhoneNumber::query()->availableTo($this->orgId())->where('status', 'active')->get(['id', 'e164', 'label']);
    }

    /** This workspace's agents, without the deleted ones. */
    private function agentQuery(): Builder
    {
        return VoiceAgent::query()->where('organization_id', $this->orgId())->where('status', '!=', VoiceAgent::STATUS_DELETED);
    }

    /** @return array<string, mixed> */
    private function validateAgent(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:150'],
            'template' => ['required', Rule::in(array_keys(VoiceAgentTemplates::all()))],
            'objective' => ['nullable', 'string', 'max:1500'],
            'voice_id' => ['nullable', 'string', 'max:100'],
            'language' => ['nullable', 'string', 'max:20'],
            'personality' => ['required', Rule::in(['professional', 'friendly', 'consultative', 'energetic'])],
            'speaking_speed' => ['required', Rule::in(['slow', 'normal', 'fast'])],
            'opening_line' => ['nullable', 'string', 'max:500'],
            'knowledge' => ['nullable', 'array'],
            'knowledge.*' => ['nullable', 'string', 'max:4000'],
            'qualification_questions' => ['nullable', 'array', 'max:10'],
            'qualification_questions.*' => ['nullable', 'string', 'max:300'],
            'restrictions' => ['nullable', 'string', 'max:1500'],
            'transfer_number' => ['nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
        ]);

        $data['qualification_questions'] = array_values(array_filter($data['qualification_questions'] ?? []));
        $data['language'] = $data['language'] ?? 'en-US';
        if (filled($data['opening_line'] ?? null)) {
            $data['opening_line'] = VoiceAgentTemplates::withIntroduction($data['opening_line'], $data['business_name']);
        }

        return $data;
    }

    public function campaigns(): Response
    {
        $orgId = $this->orgId();

        $campaigns = VoiceCampaign::query()
            ->where('organization_id', $orgId)
            ->with(['agent:id,name,template,status', 'phoneNumber:id,e164,status'])
            ->withCount([
                'campaignContacts as contacts_total',
                'campaignContacts as contacts_pending' => fn ($q) => $q->where('status', 'pending'),
                'campaignContacts as contacts_excluded' => fn ($q) => $q->where('status', 'excluded'),
                'campaignContacts as contacts_waiting' => fn ($q) => $q->whereIn('status', VoiceCampaignService::WAITING),
                'campaignContacts as contacts_finished' => fn ($q) => $q->whereIn('status', ['completed', 'failed']),
                'sessions as calls_total' => fn ($q) => $q->countsAsCall(),
                'sessions as calls_answered' => fn ($q) => $q->where('duration_seconds', '>', 0),
                'sessions as qualified' => fn ($q) => $q->whereIn('outcome', ['interested', 'appointment_requested', 'appointment_booked']),
            ])
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE['campaigns']);

        return Inertia::render('crm/AiCalling/Campaigns', [
            'campaigns' => $campaigns,
            'agents' => VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->get(['id', 'name', 'business_name', 'template']),
            'numbers' => $this->activeNumbers(),
            'shared_numbers' => app(VoiceNumberPicker::class)->shared(),
            'defaults' => config('ai_calling.defaults'),
            'timezone' => $this->user()->timezone ?: 'UTC',
            'timezones' => $this->timezoneChoices(),
        ]);
    }

    /**
     * Every time zone the form accepts, labelled so people can pick without knowing the format.
     *
     * @return list<array{value: string, label: string, sublabel: string}>
     */
    private function timezoneChoices(): array
    {
        $now = new DateTimeImmutable;

        return array_map(function (string $zone) use ($now) {
            $parts = explode('/', str_replace('_', ' ', $zone));
            $region = count($parts) > 1 ? array_shift($parts) : '';

            return [
                'value' => $zone,
                'label' => implode(', ', array_reverse($parts)).' (GMT'.$now->setTimezone(new DateTimeZone($zone))->format('P').')',
                'sublabel' => $region,
            ];
        }, DateTimeZone::listIdentifiers());
    }

    public function storeCampaign(Request $request, VoiceLeadSource $leads, VoiceContactImporter $importer): RedirectResponse
    {
        $user = $this->user();
        $orgId = $this->orgId();
        $d = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'agent_id' => ['required', Rule::exists('voice_agents', 'id')->where('organization_id', $orgId)->whereNot('status', VoiceAgent::STATUS_DELETED)],
            // With shared numbers the platform picks the number for each call, so none is chosen here.
            'phone_number_id' => app(VoiceNumberPicker::class)->shared()
                ? ['prohibited']
                : ['required', Rule::exists('voice_phone_numbers', 'id')->where('organization_id', $orgId)->where('shared', 0)],
            'objective' => ['required', Rule::in(['lead_qualification', 'appointment_booking', 'follow_up', 'event_registration'])],
            'timezone' => ['required', 'timezone:all'],
            'calling_hours_start' => ['required', 'date_format:H:i'],
            'calling_hours_end' => ['required', 'date_format:H:i', 'after:calling_hours_start'],
            'calling_days' => ['required', 'array', 'min:1'],
            'calling_days.*' => ['integer', 'between:1,7'],
            'max_concurrent' => ['required', 'integer', 'between:1,10'],
            'daily_call_limit' => ['required', 'integer', 'between:1,2000'],
            'max_attempts' => ['required', 'integer', 'between:1,5'],
            'retry_interval_minutes' => ['required', 'integer', 'between:15,10080'],
            'max_call_seconds' => ['required', 'integer', 'between:60,1500'],
        ]);

        // Checked before anything is saved, so a mistake in the choice of people does not leave an empty campaign.
        $picked = $request->input('lists') ? $this->pickedPeople($request, $leads) : null;

        $campaign = VoiceCampaign::query()->create($d + ['user_id' => $user->id, 'organization_id' => $orgId, 'status' => 'draft']);
        $this->audit('campaign_created', "Created campaign {$campaign->name}", 'voice_campaign', $campaign->id, [
            'hours' => $campaign->calling_hours_start.'-'.$campaign->calling_hours_end, 'max_concurrent' => $campaign->max_concurrent,
            'daily_limit' => $campaign->daily_call_limit, 'max_call_seconds' => $campaign->max_call_seconds,
        ]);

        // The newest campaign is on the first page.
        $list = redirect()->route('ai-calling.campaigns');

        if ($picked) {
            return $list->with('success', 'Campaign created. '.$this->addPickedPeople($campaign, $picked, $importer));
        }

        return $list->with('success', 'Campaign created. Add people, then start it.');
    }

    /** A page of the user's lead lists with how many people in each can be called. */
    public function leadLists(Request $request, VoiceLeadSource $leads): JsonResponse
    {
        $d = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);

        $page = (int) ($d['page'] ?? 1);
        $body = $leads->lists($this->user()->id, (string) ($d['search'] ?? ''), $page);
        // The totals are for the whole account, so they come once, with the first page.
        if ($page === 1) {
            $body['summary'] = $leads->summary($this->user()->id);
        }

        return response()->json($body);
    }

    public function leadListPeople(Request $request, VoiceLeadSource $leads): JsonResponse
    {
        $d = $request->validate([
            'list_id' => ['required', 'string', 'max:191'],
            'src' => ['required', Rule::in(['aud', 'sn', 'csv'])],
            'search' => ['nullable', 'string', 'max:100'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($leads->listPeople($this->user()->id, $d['list_id'], $d['src'], (string) ($d['search'] ?? ''), (int) ($d['after'] ?? 0)));
    }

    public function addLeads(Request $request, int $id, VoiceLeadSource $leads, VoiceContactImporter $importer): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->findOrFail($id);

        return back()->with('success', $this->addPickedPeople($campaign, $this->pickedPeople($request, $leads), $importer));
    }

    /**
     * The people chosen from lead lists.
     *
     * @return array{rows: list<array<string, mixed>>, no_code: int}
     */
    private function pickedPeople(Request $request, VoiceLeadSource $leads): array
    {
        $d = $request->validate([
            'lists' => ['required', 'array', 'max:100'],
            'lists.*.list_id' => ['required', 'string', 'max:191'],
            'lists.*.src' => ['required', Rule::in(['aud', 'sn', 'csv'])],
            'lists.*.select_all' => ['boolean'],
            'lists.*.lead_ids' => ['array', 'max:'.VoiceLeadSource::MAX_PER_ADD],
            'lists.*.lead_ids.*' => ['integer'],
            'lists.*.excluded_ids' => ['array', 'max:'.VoiceLeadSource::MAX_PER_ADD],
            'lists.*.excluded_ids.*' => ['integer'],
        ], [
            'lists.required' => 'Choose who to add.',
        ]);

        $found = $leads->selected($this->user()->id, $d['lists']);

        if ($found['rows'] === []) {
            throw ValidationException::withMessages(['lists' => $found['no_code'] > 0
                ? 'None of those numbers has a country code, so they cannot be called.'
                : 'Choose at least one person with a phone number.']);
        }
        if (count($found['rows']) > VoiceLeadSource::MAX_PER_ADD) {
            throw ValidationException::withMessages(['lists' => 'Add at most '.number_format(VoiceLeadSource::MAX_PER_ADD).' people at a time.']);
        }

        return $found;
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, no_code: int}  $picked
     * @return string what happened, in words for the user
     */
    private function addPickedPeople(VoiceCampaign $campaign, array $picked, VoiceContactImporter $importer): string
    {
        $user = $this->user();
        $imported = $importer->import($user->id, $this->orgId(), $picked['rows'], 'leads:campaign-'.$campaign->id);
        $res = app(VoiceCampaignService::class)->addPeople($campaign, $imported['contact_ids']);

        $this->audit('leads_added', "Added people from lead lists to {$campaign->name}", 'voice_campaign', $campaign->id, $res + [
            'without_country_code' => $picked['no_code'],
        ]);

        $people = fn (int $n) => $n === 1 ? '1 person' : number_format($n).' people';

        return implode(' ', array_filter([
            $people($res['added']).' added.',
            $res['already'] ? $people($res['already']).' already on the list.' : null,
            $res['blocked'] ? $people($res['blocked']).' left off: they asked not to be called.' : null,
            $picked['no_code'] ? $people($picked['no_code']).' skipped: no country code on the number.' : null,
        ]));
    }

    public function addContacts(Request $request, int $id, VoiceContactImporter $importer): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->findOrFail($id);
        $request->validate([
            'file' => ['required_without:csv', 'file', 'max:10240', 'mimes:csv,txt,xlsx,xls,ods'],
            'csv' => ['required_without:file', 'nullable', 'string', 'max:500000'],
        ]);

        $rows = $request->hasFile('file')
            ? $this->rowsFromUpload($request->file('file'))
            : $this->parseCsv((string) $request->input('csv'));
        if ($rows === []) {
            return back()->with('error', 'No rows found. The first line must be a header (name,phone,company).');
        }
        if (count($rows) > 5000) {
            return back()->with('error', 'Import at most 5,000 contacts at a time.');
        }

        $user = $this->user();
        $res = $importer->import($user->id, $this->orgId(), $rows, 'csv:campaign-'.$campaign->id);

        $enrolled = app(VoiceCampaignService::class)->addPeople($campaign, $res['contact_ids']);

        $this->audit('contacts_imported', "Imported contacts into {$campaign->name}", 'voice_campaign', $campaign->id, [
            'created' => $res['created'], 'updated' => $res['updated'], 'invalid' => $res['invalid'], 'left_off' => $enrolled['blocked'],
        ]);

        $summary = sprintf('%d added, %d updated, %d invalid.', $res['created'], $res['updated'], $res['invalid']);

        return back()->with('success', $enrolled['blocked'] ? $summary." {$enrolled['blocked']} left off: they asked not to be called." : $summary);
    }

    /** @return list<array<string, string>> */
    /**
     * Rows from an uploaded CSV, Excel or OpenDocument file, keyed by the header names.
     *
     * @return list<array<string, string>>
     */
    private function rowsFromUpload(UploadedFile $file): array
    {
        try {
            $sheet = app(OutreachSpreadsheetReader::class)->read($file);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $sheet['headers']);
        $rows = [];
        foreach ($sheet['rows'] as $cells) {
            $row = [];
            foreach ($headers as $i => $header) {
                if ($header !== '') {
                    $row[$header] = trim((string) ($cells[$i] ?? ''));
                }
            }
            if (array_filter($row, fn ($v) => $v !== '')) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function parseCsv(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
        if (count($lines) < 2) {
            return [];
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines)));
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $rows[] = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
        }

        return $rows;
    }

    /** A campaign can be deleted once it is stopped, completed or not started. Its call history is kept. */
    public function destroyCampaign(int $id): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->findOrFail($id);

        if (! in_array($campaign->status, VoiceCampaignService::DELETABLE, true)) {
            return back()->with('error', "Stop {$campaign->name} before you delete it.");
        }

        $name = $campaign->name;
        $campaign->delete();
        $this->audit('campaign_deleted', "Deleted campaign {$name}", 'voice_campaign', $id);

        return back()->with('success', "Deleted {$name}.");
    }

    public function bulkDestroyCampaigns(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
        ]);

        $found = VoiceCampaign::query()->where('organization_id', $this->orgId())->whereIn('id', $d['ids'])->get();
        $deletable = $found->filter(fn (VoiceCampaign $c) => in_array($c->status, VoiceCampaignService::DELETABLE, true));

        foreach ($deletable as $campaign) {
            $this->audit('campaign_deleted', "Deleted campaign {$campaign->name}", 'voice_campaign', $campaign->id);
            $campaign->delete();
        }

        $skipped = $found->count() - $deletable->count();
        $message = $deletable->count().' '.($deletable->count() === 1 ? 'campaign' : 'campaigns').' deleted.';

        return back()->with('success', $skipped > 0
            ? $message." {$skipped} still running or paused: stop them first."
            : $message);
    }

    public function setCampaignStatus(Request $request, int $id): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->with(['agent', 'phoneNumber'])->findOrFail($id);
        $d = $request->validate([
            'action' => ['required', Rule::in(array_keys(VoiceCampaignService::ACTIONS))],
            'agent_id' => ['nullable', 'integer'],
            'phone_number_id' => ['nullable', 'integer'],
        ]);

        if ($d['action'] === 'restart' && $campaign->status === 'stopped') {
            $this->replaceUnavailable($campaign, $d);
        }

        $result = app(VoiceCampaignService::class)->setStatus($campaign, $d['action'], $request->user());

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * A stopped campaign can outlive its agent or number, so restarting it may name new ones.
     * Ones that still work are never swapped here. Saved only if the restart goes ahead.
     *
     * @param  array{agent_id?: int|null, phone_number_id?: int|null}  $d
     */
    private function replaceUnavailable(VoiceCampaign $campaign, array $d): void
    {
        if ($campaign->agent?->status !== 'published' && ! empty($d['agent_id'])) {
            $campaign->agent()->associate($this->agentQuery()->where('status', 'published')->findOrFail($d['agent_id']));
        }
        if (! app(VoiceNumberPicker::class)->shared() && $campaign->phoneNumber?->status !== 'active' && ! empty($d['phone_number_id'])) {
            $campaign->phoneNumber()->associate(VoicePhoneNumber::query()
                ->ownedBy($this->orgId())->where('status', 'active')->findOrFail($d['phone_number_id']));
        }
    }

    /** Calls the number typed in, so the user can hear an agent before it calls anyone else. */
    public function testCall(Request $request, VoiceTestCall $calls, VoiceContactImporter $importer): JsonResponse
    {
        // Answered as JSON here: this app otherwise redirects when validation fails outside the API.
        $refuse = fn (string $field, string $message) => response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);

        $validator = Validator::make($request->all(), [
            'agent_id' => ['required', 'integer'],
            'phone_number_id' => [app(VoiceNumberPicker::class)->shared() ? 'nullable' : 'required', 'integer'],
            'to' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:80'],
        ], [
            'to.required' => 'Enter your phone number.',
        ]);
        if ($validator->fails()) {
            $field = (string) $validator->errors()->keys()[0];

            return $refuse($field, $validator->errors()->first($field));
        }
        $d = $validator->validated();

        $to = $importer->normalizePhone($d['to']);
        if ($to === null) {
            return $refuse('to', 'Start with + and the country code, for example +1 or +44.');
        }

        $agent = $this->agentQuery()->findOrFail($d['agent_id']);
        $number = app(VoiceNumberPicker::class)->shared()
            ? app(VoiceNumberPicker::class)->forDestination($to)
            : VoicePhoneNumber::query()->ownedBy($this->orgId())->findOrFail($d['phone_number_id']);
        if (! $number) {
            return response()->json(['message' => 'No calling number is set up yet. Please contact support.'], 422);
        }

        try {
            $session = $calls->place($this->user(), $agent, $number, $to, $d['name'] ?? null);
        } catch (VoiceTestCallException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->testCallState($session));
    }

    /** Where a test call has got to; asks for the result if it has not arrived yet. */
    public function testCallStatus(int $id, VoiceCallSync $sync): JsonResponse
    {
        $session = $this->testSession($id);

        $waiting = in_array($session->status, VoiceCallSession::ACTIVE_STATUSES, true)
            || ($session->status === 'ended' && $session->analysis === null);
        if ($waiting && $session->provider_call_id && cache()->add("ai_calling.sync_call.{$session->id}", true, 2)) {
            $sync->sync($session);
            $session->refresh();
        }

        return response()->json($this->testCallState($session));
    }

    /** The test call still going, so the window can show it again and end it. */
    public function activeTestCall(VoiceTestCall $calls): JsonResponse
    {
        $session = $calls->active($this->orgId());

        return response()->json(['call' => $session ? $this->testCallState($session) : null]);
    }

    public function endTestCall(int $id, VoiceTestCall $calls): JsonResponse
    {
        try {
            $session = $calls->end($this->testSession($id));
        } catch (VoiceTestCallException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->testCallState($session));
    }

    private function testSession(int $id): VoiceCallSession
    {
        $session = VoiceCallSession::query()->where('organization_id', $this->orgId())->findOrFail($id);
        abort_unless($session->isTest(), 404);

        return $session;
    }

    /** @return array<string, mixed> */
    private function testCallState(VoiceCallSession $session): array
    {
        return [
            'id' => $session->id,
            'agent_id' => $session->agent_id,
            'to' => $session->to_number,
            'age_seconds' => (int) max(0, $session->created_at?->diffInSeconds(now()) ?? 0),
            'status' => $session->status,
            'outcome' => $session->outcome,
            'duration_seconds' => $session->duration_seconds,
            'summary' => $session->summary,
            'transcript' => $session->transcript,
            // The summary is written a little after the call ends. A call nobody spoke on has none to wait for.
            'complete' => in_array($session->status, ['failed', 'skipped'], true)
                || ($session->status === 'ended' && ($session->analysis !== null || ($session->duration_seconds !== null && (int) $session->duration_seconds === 0))),
        ];
    }

    public function history(Request $request): Response
    {
        $orgId = $this->orgId();
        $outcome = $request->query('outcome');

        // Pick up results that were never pushed to us, without delaying the page.
        if (cache()->add("ai_calling.sync.{$orgId}", true, 20)) {
            defer(fn () => app(VoiceCallSync::class)->syncPending($orgId));
        }

        $sessions = VoiceCallSession::query()
            ->where('organization_id', $orgId)
            ->when($outcome, fn ($q) => $q->where('outcome', $outcome))
            ->with(['contact:id,name,company', 'agent:id,name,template', 'campaign:id,name'])
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE['history'])
            ->withQueryString()
            ->through(fn (VoiceCallSession $s) => [
                'id' => $s->id,
                'is_test' => $s->isTest(),
                'contact' => $s->contact?->name ?: $s->to_number,
                'company' => $s->contact?->company,
                'agent' => $s->agent?->name,
                'agent_template' => $s->agent?->template,
                'agent_version' => $s->agent_version,
                'campaign' => $s->campaign?->name,
                'status' => $s->status,
                'outcome' => $s->outcome,
                'duration_seconds' => $s->duration_seconds,
                'interest_score' => $s->interest_score,
                'summary' => $s->summary,
                'next_action' => data_get($s->analysis, 'next_action'),
                'main_problem' => data_get($s->analysis, 'main_problem'),
                'objections' => data_get($s->analysis, 'objections'),
                // Long, and rarely read: fetched when the call is opened.
                'has_transcript' => filled($s->transcript),
                'has_recording' => filled($s->recording_url),
                'created_at' => $s->created_at?->toIso8601String(),
            ]);

        return Inertia::render('crm/AiCalling/History', ['sessions' => $sessions, 'outcome' => $outcome]);
    }

    public function historyTranscript(int $id): JsonResponse
    {
        $session = VoiceCallSession::query()->where('organization_id', $this->orgId())->findOrFail($id);

        return response()->json(['transcript' => (string) $session->transcript]);
    }

    /** The audio of one call, passed through so that where it is stored stays private. */
    public function historyRecording(Request $request, int $id, VoiceRecording $recordings): StreamedResponse
    {
        $session = VoiceCallSession::query()->where('organization_id', $this->orgId())->findOrFail($id);
        // Players ask for one part at a time, which is what makes skipping work.
        $range = (string) $request->header('Range');
        $audio = $recordings->open($session, preg_match('/^bytes=\d*-\d*$/', $range) ? $range : null);
        abort_if($audio === null, 404);

        $body = $audio->toPsrResponse()->getBody();
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(65536);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, $audio->status(), array_filter([
            'Content-Type' => 'audio/wav',
            'Content-Length' => $audio->header('Content-Length'),
            'Content-Range' => $audio->header('Content-Range'),
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Disposition' => "{$disposition}; filename=\"call-{$session->id}.wav\"",
        ]));
    }

    public function appointments(Request $request): Response|RedirectResponse
    {
        $all = VoiceAppointment::query()->where('organization_id', $this->orgId());
        $upcoming = (clone $all)->where('starts_at', '>=', now());
        $earlier = (clone $all)->where('starts_at', '<', now());

        $counts = [
            'upcoming' => (clone $upcoming)->count(),
            'confirmed' => (clone $upcoming)->where('status', 'confirmed')->count(),
            'earlier' => (clone $earlier)->count(),
        ];
        $when = $request->query('when');
        if (! in_array($when, ['upcoming', 'earlier'], true)) {
            $when = ! $counts['upcoming'] && $counts['earlier'] ? 'earlier' : 'upcoming';
        }

        // Soonest first for what is coming, newest first for what is over.
        $rows = ($when === 'upcoming' ? $upcoming->orderBy('starts_at') : $earlier->orderByDesc('starts_at'))
            ->orderByDesc('id')
            ->with(['contact:id,name,company,phone_e164', 'session:id,summary,interest_score'])
            ->paginate(self::PER_PAGE['appointments'])
            ->withQueryString();
        // Appointments move to "earlier" as time passes, which can empty the last page.
        if ($rows->isEmpty() && $rows->currentPage() > 1) {
            return redirect($rows->url($rows->lastPage()));
        }
        $rows->through(fn (VoiceAppointment $a) => [
            'id' => $a->id,
            'name' => $a->prospect_name ?: $a->contact?->name,
            'company' => $a->contact?->company,
            'phone' => $a->contact?->phone_e164,
            'email' => $a->prospect_email,
            'starts_at' => $a->starts_at->toIso8601String(),
            'status' => $a->status,
            'meeting_url' => $a->meeting_url,
            'summary' => $a->session?->summary,
            'interest_score' => $a->session?->interest_score,
        ]);

        return Inertia::render('crm/AiCalling/Appointments', ['appointments' => $rows, 'when' => $when, 'counts' => $counts]);
    }

    public function activity(Request $request): Response
    {
        $orgId = $this->orgId();
        $severity = $request->query('severity');
        $severity = in_array($severity, ['info', 'warning'], true) ? $severity : null;

        $logs = VoiceAuditLog::query()
            ->where('organization_id', $orgId)
            ->forCustomers()
            ->when($severity, fn ($q) => $q->where('severity', $severity))
            ->with('user:id,name')
            ->latest('id')
            ->paginate(self::PER_PAGE['activity'])
            ->withQueryString()
            ->through(fn ($l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'actor' => $l->actor === 'system' ? 'System' : ($l->user?->name ?? 'User'),
                'action' => $l->action,
                'severity' => $l->severity,
                'summary' => $l->summary,
                // Internal references mean nothing to a customer, and error text names our providers.
                'meta' => is_array($l->meta) ? (Arr::except($l->meta, ['error', 'user', 'via', 'provider_call_id', 'campaign_id', 'agent_version', 'released']) ?: null) : null,
            ]);

        return Inertia::render('crm/AiCalling/Activity', [
            'logs' => $logs,
            'severity' => $severity,
        ]);
    }

    public function toggleRecording(Request $request): RedirectResponse
    {
        $on = $request->boolean('on');
        VoiceSetting::query()->updateOrCreate(['organization_id' => $this->orgId()], ['recording_enabled' => $on]);
        $this->audit($on ? 'recording_enabled' : 'recording_disabled', $on ? 'Call recording turned ON' : 'Call recording turned OFF', null, null, [], $on ? 'warning' : 'info');

        return back()->with('success', $on
            ? 'Call recording enabled. Republish your agents to apply it. You are responsible for recording consent where the law requires it.'
            : 'Call recording disabled. Republish your agents to apply it.');
    }

    /** Emails after calls are each person's own choice, and off until they turn them on. */
    public function toggleCallEmails(Request $request): RedirectResponse
    {
        $on = $request->boolean('on');
        $this->user()->forceFill(['ai_call_emails' => $on])->save();
        $this->audit($on ? 'call_emails_enabled' : 'call_emails_disabled', $on ? 'Turned on emails after calls' : 'Turned off emails after calls');

        return back()->with('success', $on ? 'You will get an email after every call.' : 'Emails after calls are off.');
    }

    public function toggleKillSwitch(Request $request): RedirectResponse
    {
        $on = $request->boolean('on');
        VoiceSetting::query()->updateOrCreate(['organization_id' => $this->orgId()], ['kill_switch' => $on]);
        $this->audit($on ? 'kill_switch_on' : 'kill_switch_off', $on ? 'EMERGENCY STOP activated: all AI calling halted' : 'Emergency stop released', null, null, [], $on ? 'warning' : 'info');

        return back()->with($on ? 'error' : 'success', $on ? 'Emergency stop is ON. No AI calls will be placed.' : 'Emergency stop released.');
    }

    /** Numbers this customer can pick (JSON, loaded when the picker opens). */
    public function freeNumbers(VoiceNumberService $numbers): JsonResponse
    {
        if (app(VoiceNumberPicker::class)->shared()) {
            return response()->json(['numbers' => [], 'can_buy' => false, 'message' => self::SHARED_NUMBERS_MESSAGE]);
        }

        $canBuy = (bool) config('ai_calling.numbers.allow_purchase');

        try {
            return response()->json([
                'numbers' => $numbers->freeNumbers($this->orgId()),
                'can_buy' => $canBuy,
                'id_check' => $canBuy ? $numbers->idCheckCountries() : [],
                'pending' => $numbers->pendingNumbers($this->orgId()),
                'support_email' => config('ai_calling.billing.support_email'),
            ]);
        } catch (Throwable $e) {
            $this->auditLookupFailure($e);

            return response()->json(['numbers' => [], 'can_buy' => $canBuy, 'message' => 'We could not load numbers right now. Please try again.']);
        }
    }

    public function searchNumbers(Request $request, VoiceNumberService $numbers): JsonResponse
    {
        if (app(VoiceNumberPicker::class)->shared()) {
            return response()->json(['numbers' => [], 'message' => self::SHARED_NUMBERS_MESSAGE]);
        }

        $d = $request->validate(['country' => ['required', 'alpha', 'size:2'], 'area_code' => ['nullable', 'string', 'max:20']]);

        try {
            return response()->json(['numbers' => $numbers->search($d['country'], $d['area_code'] ?? null)]);
        } catch (Throwable $e) {
            $this->auditLookupFailure($e);

            return response()->json(['numbers' => [], 'message' => 'We could not search for numbers right now. Please try again.']);
        }
    }

    /** One error entry per 10 minutes so a broken carrier account shows up in the Activity log without flooding it. */
    private function auditLookupFailure(Throwable $e): void
    {
        report($e);
        if (cache()->add('ai_calling.lookup_failed.'.$this->orgId(), 1, now()->addMinutes(10))) {
            $this->audit('number_lookup_failed', 'Could not load phone numbers', null, null, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');
        }
    }

    /** Pick a free number. */
    public function connectNumber(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        if (app(VoiceNumberPicker::class)->shared()) {
            return back()->with('error', self::SHARED_NUMBERS_MESSAGE);
        }

        $d = $request->validate(['e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'label' => ['nullable', 'string', 'max:120']]);

        return $this->setUpNumber($d['e164'], fn () => $numbers->connectFree($this->orgId(), $d['e164'], $d['label'] ?? null), 'Number ready for calls.');
    }

    /** Get a brand-new number. */
    public function buyNumber(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        if (app(VoiceNumberPicker::class)->shared()) {
            return back()->with('error', self::SHARED_NUMBERS_MESSAGE);
        }

        $d = $request->validate([
            'e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'country' => ['required', 'alpha', 'size:2'],
            'label' => ['nullable', 'string', 'max:120'], 'another' => ['boolean'],
        ]);

        return $this->setUpNumber($d['e164'], fn () => $numbers->buyAndConnect($this->orgId(), $d['e164'], $d['country'], $d['label'] ?? null, (bool) ($d['another'] ?? false)), 'Your new number is ready for calls.');
    }

    /** Send the user to verify their identity, for a country that requires it. */
    public function startNumberIdCheck(Request $request, VoiceNumberService $numbers): SymfonyResponse
    {
        if (app(VoiceNumberPicker::class)->shared()) {
            return back()->with('error', self::SHARED_NUMBERS_MESSAGE);
        }

        $d = $request->validate(['country' => ['required', 'alpha', 'size:2']]);
        $country = strtoupper($d['country']);

        try {
            $url = $numbers->startIdCheck($this->orgId(), $country, route('ai-calling.index'));
        } catch (NumberSetupException $e) {
            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->audit('number_check_failed', "Could not start the identity check for a {$country} number", 'phone_number', null, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');

            return back()->with('error', 'We could not start the identity check right now. Please try again, or contact support.');
        }

        $this->audit('number_check_started', "Started the identity check for a {$country} number", 'phone_number', null, []);

        // The page lives on another site, so the browser has to leave the app to open it.
        return Inertia::location($url);
    }

    public function destroyNumber(int $id, VoiceNumberService $numbers): RedirectResponse
    {
        $number = VoicePhoneNumber::query()->ownedBy($this->orgId())->findOrFail($id);
        $e164 = $number->e164;

        try {
            $released = $numbers->remove($number);
        } catch (NumberSetupException $e) {
            // Shown in the window that asked, which may be far down the page.
            return back()->withErrors(['remove_number' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $this->audit('number_remove_failed', "Removing {$e164} failed", 'phone_number', $id, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');

            return back()->withErrors(['remove_number' => 'We could not remove that number right now. Please try again, or contact support.']);
        }

        $this->audit('number_removed', "Removed the number {$e164}", 'phone_number', $id, ['released' => $released], 'warning');

        return back()->with('success', 'Number removed.');
    }

    /** Where people who ring the shared numbers back are put through to. */
    public function saveCallbackNumber(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        $request->merge(['callback_number' => preg_replace('/[\s().-]+/', '', (string) $request->input('callback_number')) ?: null]);
        $to = $request->validate(
            ['callback_number' => ['nullable', 'regex:/^\+[1-9]\d{6,14}$/']],
            ['callback_number.regex' => 'Enter the full number, starting with + and the country code.'],
        )['callback_number'] ?? null;

        if ($to !== null && VoicePhoneNumber::query()->where('e164', $to)->exists()) {
            return back()->withErrors(['callback_number' => 'Enter a phone you can answer, not one of the calling numbers.']);
        }

        VoiceSetting::query()->updateOrCreate(['organization_id' => $this->orgId()], ['callback_number' => $to]);
        $this->audit('callback_number_set', $to ? "Callbacks now go to {$to}" : 'Callback number removed', 'organization', $this->orgId());

        return back()->with('success', $to ? "People who call back are now put through to {$to}." : 'Callback number removed.');
    }

    /** Choose the phone that rings when someone calls a number back, or stop forwarding. */
    public function forwardNumber(Request $request, int $id, VoiceNumberService $numbers): RedirectResponse
    {
        $number = VoicePhoneNumber::query()->ownedBy($this->orgId())->findOrFail($id);
        // Numbers are often typed with spaces, brackets or dashes.
        $request->merge(['forward_to' => preg_replace('/[\s().-]+/', '', (string) $request->input('forward_to')) ?: null]);
        $to = $request->validate(
            ['forward_to' => ['nullable', 'regex:/^\+[1-9]\d{6,14}$/']],
            ['forward_to.regex' => 'Enter the full number, starting with + and the country code.'],
        )['forward_to'] ?? null;

        try {
            $numbers->forward($number, $to);
        } catch (NumberSetupException $e) {
            return back()->withErrors(['forward_to' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $this->audit('number_forwarding_failed', "Changing where calls to {$number->e164} go failed", 'phone_number', $id, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');

            return back()->withErrors(['forward_to' => 'We could not save that right now. Please try again, or contact support.']);
        }

        $this->audit(
            $to ? 'number_forwarding_set' : 'number_forwarding_off',
            $to ? "Calls back to {$number->e164} now ring {$to}" : "Stopped forwarding calls back to {$number->e164}",
            'phone_number', $id,
        );

        return back()->with('success', $to ? "Calls back to this number now ring {$to}." : 'Forwarding is off.');
    }

    private function setUpNumber(string $e164, \Closure $do, string $success): RedirectResponse
    {
        try {
            $do();
        } catch (RecentPurchaseException $e) {
            // Not a failure: the window asks "this one too?" and sends it again.
            return back()->withErrors(['another_number' => $e->getMessage()]);
        } catch (NumberSetupException $e) {
            $this->audit('number_connect_failed', "Setting up {$e164} failed", 'phone_number', null, ['error' => $e->getMessage()], 'warning');

            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->audit('number_connect_failed', "Setting up {$e164} failed", 'phone_number', null, ['error' => mb_substr($e->getMessage(), 0, 300)], 'error');

            return back()->with('error', 'We could not set up that number right now. Please try again, or contact support.');
        }

        $this->audit('number_connected', "Number {$e164} is ready", 'phone_number', null, []);

        return back()->with('success', $success);
    }
}
