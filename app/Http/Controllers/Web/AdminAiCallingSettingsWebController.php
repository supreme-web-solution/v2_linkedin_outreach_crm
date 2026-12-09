<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\V2Organization;
use App\Models\VoiceSetting;
use App\V2\Voice\AiCallingSettings;
use App\V2\Voice\PublicUrl;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceCredits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/** Platform admins manage plan, number, pricing and capacity settings here instead of in .env. */
class AdminAiCallingSettingsWebController extends Controller
{
    public function index(Request $request, AiCallingSettings $settings, VoiceCredits $credits): Response
    {
        $q = trim((string) $request->query('q', ''));

        $orgs = V2Organization::query()
            ->matchingNameOrEmail($q)
            ->with('activeUsers')
            ->orderBy('name')->limit(20)->get(['id', 'name'])
            ->map(function ($o) use ($credits, $q) {
                $row = VoiceSetting::query()->where('organization_id', $o->id)->first(['unlimited', 'max_numbers', 'max_daily_calls']);

                return [
                    'id' => $o->id,
                    'name' => $o->name,
                    'emails' => $o->memberEmails($q),
                    'balance' => round($credits->balance($o->id), 2),
                    'unlimited' => $row?->unlimited === null ? 'default' : ($row->unlimited ? 'on' : 'off'),
                    'max_numbers' => $row?->max_numbers,
                    'max_daily_calls' => $row?->max_daily_calls,
                ];
            });

        return Inertia::render('admin/AiCallingSettings', [
            'settings' => $settings->describe(),
            'orgs' => $orgs,
            'q' => $q,
            'publicAddress' => PublicUrl::reachable(),
        ]);
    }

    public function update(Request $request, AiCallingSettings $settings): RedirectResponse
    {
        $rules = [];
        foreach (AiCallingSettings::definitions() as $key => $d) {
            $rules[$key] = ['nullable', ...match ($d['type']) {
                'bool' => ['boolean'],
                'int' => ['integer', 'min:0', 'max:100000'],
                'float' => ['numeric', 'min:0', 'max:1000000'],
                default => $key === 'support_email' ? ['email', 'max:191'] : ['string', 'max:500'],
            }];
        }
        $data = $request->validate($rules);

        $settings->save($data);

        Log::channel('ai_calling')->info('AI Calling settings changed', ['by' => $request->user()->id, 'keys' => array_keys($data)]);

        return back()->with('success', 'Settings saved.');
    }

    public function updateOrganization(Request $request, AiCallingSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'exists:v2_organizations,id'],
            'unlimited' => ['required', 'in:default,on,off'],
            'max_numbers' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'max_daily_calls' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $orgId = (int) $data['organization_id'];
        VoiceSetting::query()->updateOrCreate(['organization_id' => $orgId], [
            'unlimited' => match ($data['unlimited']) {
                'on' => true,
                'off' => false,
                default => null,
            },
            'max_numbers' => $data['max_numbers'] ?? null,
            'max_daily_calls' => $data['max_daily_calls'] ?? null,
        ]);

        app(VoiceAudit::class)->user($request->user(), $orgId, 'org_settings_changed', 'Workspace AI Calling plan changed by an admin', null, null, [
            'unlimited' => $data['unlimited'], 'max_numbers' => $data['max_numbers'] ?? null, 'max_daily_calls' => $data['max_daily_calls'] ?? null,
        ], 'warning');

        return back()->with('success', 'Workspace updated.');
    }
}
