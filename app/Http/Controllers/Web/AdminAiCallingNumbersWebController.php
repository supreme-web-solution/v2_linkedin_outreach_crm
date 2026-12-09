<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoicePhoneNumber;
use App\V2\Voice\AiCallingSettings;
use App\V2\Voice\NumberSetupException;
use App\V2\Voice\RecentPurchaseException;
use App\V2\Voice\VoiceNumberService;
use App\V2\Voice\ZernioVoiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Platform admins buy and manage the numbers every workspace calls from while shared numbers are on.
 */
class AdminAiCallingNumbersWebController extends Controller
{
    public function index(VoiceNumberService $numbers, ZernioVoiceClient $zernio): Response
    {
        $ready = $zernio->configured() && app(\App\V2\Voice\VoiceProviderInterface::class)->configured();
        $free = [];
        $pending = [];
        $idCheck = [];
        $problem = null;

        if ($ready) {
            try {
                $free = $numbers->sharedFree();
                $pending = $numbers->pendingSharedNumbers();
                $idCheck = $numbers->idCheckCountries();
            } catch (Throwable $e) {
                report($e);
                $problem = 'We could not reach the number provider just now. Refresh to try again.';
            }
        }

        return Inertia::render('admin/AiCallingNumbers', [
            'sharedMode' => (bool) config('ai_calling.numbers.shared_mode'),
            'ready' => $ready,
            'problem' => $problem,
            'numbers' => VoicePhoneNumber::query()->shared()->latest()->get(['id', 'e164', 'label', 'status', 'forward_to', 'last_error']),
            'free' => $free,
            'pending' => $pending,
            'idCheck' => $idCheck,
            'unfinishedCampaigns' => VoiceCampaign::query()->whereIn('status', VoiceAgent::BLOCKING_CAMPAIGN_STATUSES)->count(),
            'ownNumbers' => VoicePhoneNumber::query()->where('shared', false)->where('status', 'active')->count(),
        ]);
    }

    /** Turn shared numbers on or off for everyone. */
    public function toggle(Request $request, AiCallingSettings $settings): RedirectResponse
    {
        $on = $request->boolean('on');

        if ($on && ! VoicePhoneNumber::query()->shared()->where('status', 'active')->exists()) {
            return back()->with('error', 'Add at least one number first. With none, nobody could place a call.');
        }

        $settings->save(['shared_numbers' => $on]);
        Log::channel('ai_calling')->info('Shared calling numbers '.($on ? 'turned on' : 'turned off'), ['by' => $request->user()->id]);

        return back()->with('success', $on
            ? 'Shared numbers are on. Every workspace now calls from these numbers.'
            : 'Shared numbers are off. Workspaces use their own numbers again.');
    }

    public function search(Request $request, VoiceNumberService $numbers): JsonResponse
    {
        $d = $request->validate(['country' => ['required', 'alpha', 'size:2'], 'area_code' => ['nullable', 'string', 'max:20']]);

        try {
            return response()->json(['numbers' => $numbers->search($d['country'], $d['area_code'] ?? null)]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['numbers' => [], 'message' => 'We could not search for numbers right now. Please try again.']);
        }
    }

    /** Use a number that is already in the carrier account. */
    public function connect(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        $d = $request->validate(['e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'label' => ['nullable', 'string', 'max:120']]);

        return $this->setUp(fn () => $numbers->connectSharedFree($d['e164'], $d['label'] ?? null), 'Number added. Everyone can call from it once shared numbers are on.');
    }

    /** Buy a brand-new number. */
    public function buy(Request $request, VoiceNumberService $numbers): RedirectResponse
    {
        $d = $request->validate([
            'e164' => ['required', 'regex:/^\+[1-9]\d{6,14}$/'], 'country' => ['required', 'alpha', 'size:2'],
            'label' => ['nullable', 'string', 'max:120'], 'another' => ['boolean'],
        ]);

        return $this->setUp(
            fn () => $numbers->buyShared($d['e164'], $d['country'], $d['label'] ?? null, (bool) ($d['another'] ?? false)),
            'Number bought and added. Everyone can call from it once shared numbers are on.',
        );
    }

    /** Send the admin to verify their identity, for a country that requires it. */
    public function idCheck(Request $request, VoiceNumberService $numbers): SymfonyResponse
    {
        $d = $request->validate(['country' => ['required', 'alpha', 'size:2']]);

        try {
            $url = $numbers->startSharedIdCheck(strtoupper($d['country']), route('admin.ai-calling-numbers'));
        } catch (NumberSetupException $e) {
            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'We could not start the identity check right now. Please try again.');
        }

        return Inertia::location($url);
    }

    public function destroy(int $id, VoiceNumberService $numbers): RedirectResponse
    {
        $number = VoicePhoneNumber::query()->shared()->findOrFail($id);

        try {
            $released = $numbers->remove($number);
        } catch (NumberSetupException $e) {
            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'We could not remove that number right now. Please try again.');
        }

        // Nothing left to call from: stop sharing rather than leave every workspace stuck.
        if (! VoicePhoneNumber::query()->shared()->where('status', 'active')->exists() && config('ai_calling.numbers.shared_mode')) {
            app(AiCallingSettings::class)->save(['shared_numbers' => false]);

            return back()->with('success', 'Number removed. It was the last one, so shared numbers are now off and workspaces use their own numbers.');
        }

        return back()->with('success', $released ? 'Number removed and released: you are no longer billed for it.' : 'Number removed.');
    }

    /** Where callers end up when they ring a shared number back. */
    public function forward(Request $request, int $id, VoiceNumberService $numbers): RedirectResponse
    {
        $number = VoicePhoneNumber::query()->shared()->findOrFail($id);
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

            return back()->withErrors(['forward_to' => 'We could not save that right now. Please try again.']);
        }

        return back()->with('success', $to ? "Calls back to this number now ring {$to}." : 'Forwarding is off.');
    }

    private function setUp(\Closure $do, string $success): RedirectResponse
    {
        try {
            $do();
        } catch (RecentPurchaseException $e) {
            return back()->withErrors(['another_number' => $e->getMessage()]);
        } catch (NumberSetupException $e) {
            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'We could not set that number up. Nothing was kept, so you can try again: '.mb_substr($e->getMessage(), 0, 200));
        }

        return back()->with('success', $success);
    }
}
