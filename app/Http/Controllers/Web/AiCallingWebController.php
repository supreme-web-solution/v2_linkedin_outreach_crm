<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VoiceAgent;
use App\Models\VoiceAppointment;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Models\VoicePhoneNumber;
use App\Models\VoiceSetting;
use App\Models\VoiceUsageLedger;
use App\V2\Services\UserBootstrapService;
use App\V2\Voice\NumberSetupException;
use App\V2\Voice\VoiceAgentService;
use App\V2\Voice\VoiceAgentTemplates;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceCallSync;
use App\V2\Voice\VoiceCampaignService;
use App\V2\Voice\VoiceContactImporter;
use App\V2\Voice\VoiceCredits;
use App\V2\Voice\VoiceNumberService;
use App\V2\Voice\VoiceProviderInterface;
use App\V2\Voice\VoiceTracking;
use App\V2\Voice\ZernioVoiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AiCallingWebController extends Controller
{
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
            'health' => [
                'last_event_at' => app(VoiceTracking::class)->lastProviderEventAt(),
                'needs_attention' => app(VoiceTracking::class)->needsAttention($orgId),
            ],
            'stats' => [
                'attempted' => (clone $sessions)->count(),
                'answered' => (clone $sessions)->where('duration_seconds', '>', 0)->count(),
                'interested' => $count('interested') + $count('appointment_requested') + $count('appointment_booked'),
                'appointments' => VoiceAppointment::query()->where('organization_id', $orgId)->where('status', 'confirmed')->count(),
                'opt_outs' => $count('opted_out'),
                'in_progress' => (clone $sessions)->whereIn('status', VoiceCallSession::ACTIVE_STATUSES)->count(),
            ],
            'setup' => [
                'ready' => $provider->configured() && $zernio->configured(),
                'campaigns' => VoiceCampaign::query()->where('organization_id', $orgId)->count(),
                'numbers' => VoicePhoneNumber::query()->where('organization_id', $orgId)->where('status', 'active')->count(),
                'agents' => VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->count(),
                'credits' => $credits->unlimited($orgId) || $credits->balance($orgId) > 0,
            ],
            'numbers' => VoicePhoneNumber::query()->where('organization_id', $orgId)->latest()->get(['id', 'e164', 'label', 'status', 'last_error']),
        ]);
    }

    public function credits(VoiceCredits $credits): Response
    {
        $orgId = $this->orgId();

        return Inertia::render('crm/AiCalling/Credits', [
            'usage' => $credits->summary($orgId),
            'ledger' => VoiceUsageLedger::query()->where('organization_id', $orgId)->latest('id')->limit(50)
                ->get(['id', 'type', 'credits', 'description', 'created_at'])
                ->map(fn ($r) => ['id' => $r->id, 'type' => $r->type, 'credits' => (float) $r->credits, 'description' => $r->description, 'at' => $r->created_at?->toIso8601String()]),
            'rates' => [
                'credit_value_cents' => (float) config('ai_calling.billing.credit_value_cents'),
                'low_balance' => (float) config('ai_calling.billing.low_balance_credits'),
                'approx_credits_per_minute' => round(((float) config('ai_calling.billing.estimated_carrier_cents_per_minute') + 7) * (float) config('ai_calling.billing.markup') / max(0.01, (float) config('ai_calling.billing.credit_value_cents')), 1),
            ],
            'purchase_url' => config('ai_calling.billing.purchase_url'),
            'support_email' => config('ai_calling.billing.support_email'),
        ]);
    }

    public function agents(VoiceProviderInterface $provider): Response
    {
        $orgId = $this->orgId();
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
            'agents' => VoiceAgent::query()->where('organization_id', $orgId)->latest()->get(),
            'templates' => VoiceAgentTemplates::all(),
            'voices' => $voices['choices'],
            'default_voice_sample' => $voices['default_sample'],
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

        return back()->with('success', 'Agent created. Publish it to make it ready for campaigns.');
    }

    public function updateAgent(Request $request, int $id): RedirectResponse
    {
        $agent = VoiceAgent::query()->where('organization_id', $this->orgId())->findOrFail($id);
        $agent->fill($this->validateAgent($request))->save();

        $this->audit('agent_updated', "Edited agent {$agent->name} (draft, not live until published)", 'voice_agent', $agent->id);

        // Edits do not affect live calls until republished (new immutable version).
        return back()->with('success', 'Agent saved. Publish to apply changes to new calls.');
    }

    public function publishAgent(int $id, VoiceAgentService $service): RedirectResponse
    {
        $agent = VoiceAgent::query()->where('organization_id', $this->orgId())->findOrFail($id);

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
            $data['opening_line'] = VoiceAgentTemplates::withDisclosure($data['opening_line']);
        }

        return $data;
    }

    public function campaigns(): Response
    {
        $orgId = $this->orgId();

        $campaigns = VoiceCampaign::query()
            ->where('organization_id', $orgId)
            ->with('agent:id,name,template')
            ->withCount([
                'campaignContacts as contacts_total',
                'campaignContacts as contacts_pending' => fn ($q) => $q->where('status', 'pending'),
                'campaignContacts as contacts_excluded' => fn ($q) => $q->where('status', 'excluded'),
                'sessions as calls_total',
                'sessions as calls_answered' => fn ($q) => $q->where('duration_seconds', '>', 0),
                'sessions as qualified' => fn ($q) => $q->whereIn('outcome', ['interested', 'appointment_requested', 'appointment_booked']),
            ])
            ->latest()
            ->get();

        return Inertia::render('crm/AiCalling/Campaigns', [
            'campaigns' => $campaigns,
            'agents' => VoiceAgent::query()->where('organization_id', $orgId)->where('status', 'published')->get(['id', 'name', 'business_name', 'template']),
            'numbers' => VoicePhoneNumber::query()->where('organization_id', $orgId)->where('status', 'active')->get(['id', 'e164', 'label']),
            'defaults' => config('ai_calling.defaults'),
            'timezone' => $this->user()->timezone ?: 'UTC',
        ]);
    }

    public function storeCampaign(Request $request): RedirectResponse
    {
        $user = $this->user();
        $orgId = $this->orgId();
        $d = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'agent_id' => ['required', Rule::exists('voice_agents', 'id')->where('organization_id', $orgId)],
            'phone_number_id' => ['required', Rule::exists('voice_phone_numbers', 'id')->where('organization_id', $orgId)],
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

        $campaign = VoiceCampaign::query()->create($d + ['user_id' => $user->id, 'organization_id' => $orgId, 'status' => 'draft']);
        $this->audit('campaign_created', "Created campaign {$campaign->name}", 'voice_campaign', $campaign->id, [
            'hours' => $campaign->calling_hours_start.'-'.$campaign->calling_hours_end, 'max_concurrent' => $campaign->max_concurrent,
            'daily_limit' => $campaign->daily_call_limit, 'max_call_seconds' => $campaign->max_call_seconds,
        ]);

        return back()->with('success', 'Campaign created. Add contacts, then start it.');
    }

    public function addContacts(Request $request, int $id, VoiceContactImporter $importer): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->findOrFail($id);
        $request->validate(['csv' => ['required', 'string', 'max:500000']]);

        $rows = $this->parseCsv((string) $request->input('csv'));
        if ($rows === []) {
            return back()->with('error', 'No rows found. The first line must be a header (name,phone,company,consent_status,consent_evidence).');
        }
        if (count($rows) > 5000) {
            return back()->with('error', 'Import at most 5,000 contacts at a time.');
        }

        $user = $this->user();
        $res = $importer->import($user->id, $this->orgId(), $rows, 'csv:campaign-'.$campaign->id);

        foreach (array_chunk($res['contact_ids'], 500) as $chunk) {
            $existing = VoiceCampaignContact::query()->where('campaign_id', $campaign->id)->whereIn('contact_id', $chunk)->pluck('contact_id')->all();
            $new = array_diff($chunk, $existing);
            VoiceCampaignContact::query()->insert(array_map(fn ($cid) => [
                'campaign_id' => $campaign->id, 'contact_id' => $cid, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ], $new));
        }

        $this->audit('contacts_imported', "Imported contacts into {$campaign->name}", 'voice_campaign', $campaign->id, [
            'created' => $res['created'], 'updated' => $res['updated'], 'invalid' => $res['invalid'], 'without_consent' => $res['no_consent'],
        ], $res['no_consent'] > 0 ? 'warning' : 'info');

        return back()->with('success', sprintf(
            '%d added, %d updated, %d invalid. %d without consent evidence will never be called.',
            $res['created'], $res['updated'], $res['invalid'], $res['no_consent'],
        ));
    }

    /** @return list<array<string, string>> */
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

    public function setCampaignStatus(Request $request, int $id): RedirectResponse
    {
        $campaign = VoiceCampaign::query()->where('organization_id', $this->orgId())->with(['agent', 'phoneNumber'])->findOrFail($id);
        $action = $request->validate(['action' => ['required', Rule::in(['start', 'pause', 'resume', 'stop'])]])['action'];

        $result = app(VoiceCampaignService::class)->setStatus($campaign, $action, $request->user());

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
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
            ->paginate(25)
            ->withQueryString()
            ->through(fn (VoiceCallSession $s) => [
                'id' => $s->id,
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
                'transcript' => $s->transcript,
                'created_at' => $s->created_at?->toIso8601String(),
            ]);

        return Inertia::render('crm/AiCalling/History', ['sessions' => $sessions, 'outcome' => $outcome]);
    }

    public function appointments(): Response
    {
        $rows = VoiceAppointment::query()
            ->where('organization_id', $this->orgId())
            ->with(['contact:id,name,company,phone_e164', 'session:id,summary,interest_score'])
            ->orderByDesc('starts_at')
            ->limit(200)
            ->get()
            ->map(fn (VoiceAppointment $a) => [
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

        return Inertia::render('crm/AiCalling/Appointments', ['appointments' => $rows]);
    }

    public function activity(Request $request): Response
    {
        $orgId = $this->orgId();
        $severity = $request->query('severity');
        $isAdmin = (bool) $request->user()->is_platform_admin;

        $logs = VoiceAuditLog::query()
            ->where('organization_id', $orgId)
            ->when(in_array($severity, ['info', 'warning', 'error'], true), fn ($q) => $q->where('severity', $severity))
            ->with('user:id,name')
            ->latest('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn ($l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'actor' => $l->actor === 'system' ? 'System' : ($l->user?->name ?? 'User'),
                'action' => $l->action,
                'severity' => $l->severity,
                'summary' => $l->summary,
                // Raw error text names our providers; only platform admins see it.
                'meta' => $isAdmin || ! is_array($l->meta) ? $l->meta : Arr::except($l->meta, ['error']),
            ]);

        return Inertia::render('crm/AiCalling/Activity', [
            'logs' => $logs,
            'severity' => $severity,
            'attention' => app(VoiceTracking::class)->needsAttention($orgId),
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
        $canBuy = (bool) config('ai_calling.numbers.allow_purchase');

        try {
            return response()->json(['numbers' => $numbers->freeNumbers($this->orgId()), 'can_buy' => $canBuy]);
        } catch (Throwable $e) {
            $this->auditLookupFailure($e);

            return response()->json(['numbers' => [], 'can_buy' => $canBuy, 'message' => 'We could not load numbers right now. Please try again.']);
        }
    }

    public function searchNumbers(Request $request, VoiceNumberService $numbers): JsonResponse
    {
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
        $d = $request->validate(['e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'label' => ['nullable', 'string', 'max:120']]);

        return $this->setUpNumber($d['e164'], fn () => $numbers->connectFree($this->orgId(), $d['e164'], $d['label'] ?? null), 'Number ready for calls.');
    }

    /** Get a brand-new number. */
    public function buyNumber(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        $d = $request->validate(['e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'country' => ['required', 'alpha', 'size:2'], 'label' => ['nullable', 'string', 'max:120']]);

        return $this->setUpNumber($d['e164'], fn () => $numbers->buyAndConnect($this->orgId(), $d['e164'], $d['country'], $d['label'] ?? null), 'Your new number is ready for calls.');
    }

    private function setUpNumber(string $e164, \Closure $do, string $success): RedirectResponse
    {
        try {
            $do();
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
