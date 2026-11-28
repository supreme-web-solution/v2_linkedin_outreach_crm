<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\V2Organization;
use App\Models\VoiceUsageLedger;
use App\V2\Voice\VoiceAudit;
use App\V2\Voice\VoiceCredits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Platform admins top up (or correct) an organization's AI Calling credits. */
class AdminAiCallingCreditsWebController extends Controller
{
    public function index(Request $request, VoiceCredits $credits): Response
    {
        $q = trim((string) $request->query('q', ''));

        $orgs = V2Organization::query()
            ->matchingNameOrEmail($q)
            ->with('activeUsers')
            ->orderBy('name')
            ->limit(25)
            ->get(['id', 'name'])
            ->map(fn ($o) => [
                'id' => $o->id,
                'name' => $o->name,
                'emails' => $o->memberEmails($q),
                'balance' => round($credits->balance($o->id), 2),
            ]);

        $recent = VoiceUsageLedger::query()
            ->whereIn('type', ['credit_purchase', 'admin_grant', 'admin_adjustment'])
            ->latest('id')->limit(15)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'organization' => V2Organization::query()->where('id', $r->organization_id)->value('name'),
                'credits' => (float) $r->credits,
                'description' => $r->description,
                'at' => $r->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/AiCallingCredits', ['orgs' => $orgs, 'recent' => $recent, 'q' => $q]);
    }

    public function grant(Request $request, VoiceCredits $credits): RedirectResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'exists:v2_organizations,id'],
            'credits' => ['required', 'numeric', 'not_in:0', 'between:-100000,100000'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        $orgId = (int) $data['organization_id'];
        $amount = (float) $data['credits'];
        $note = trim((string) ($data['note'] ?? ''));

        // A negative amount is a correction; never let it push the balance below zero.
        if ($amount < 0 && $credits->balance($orgId) + $amount < 0) {
            return back()->with('error', 'That would take the balance below zero.');
        }

        $description = mb_substr(($amount > 0 ? 'Admin credit grant' : 'Admin adjustment').' by '.$request->user()->name.($note !== '' ? ": {$note}" : ''), 0, 191);
        if ($amount > 0) {
            $credits->grant($orgId, $amount, $description, 'admin_grant');
        } else {
            VoiceUsageLedger::query()->create([
                'organization_id' => $orgId, 'type' => 'admin_adjustment', 'credits' => $amount, 'description' => mb_substr($description, 0, 191),
            ]);
        }

        app(VoiceAudit::class)->user($request->user(), $orgId, 'credits_'.($amount > 0 ? 'granted' : 'adjusted'), ($amount > 0 ? 'Granted ' : 'Removed ').abs($amount).' AI Calling credits', null, null, ['credits' => $amount, 'note' => $note], 'warning');

        return back()->with('success', 'Credits updated.');
    }
}
