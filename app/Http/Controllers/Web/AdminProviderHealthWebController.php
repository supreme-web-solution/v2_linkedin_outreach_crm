<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ProviderIncident;
use App\V2\Services\ProviderHealth;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class AdminProviderHealthWebController extends Controller
{
    public function index(): Response
    {
        ProviderHealth::closeQuietRateLimits();

        $open = ProviderIncident::query()->open()->orderByDesc('last_seen_at')->get();
        $recent = ProviderIncident::query()
            ->where('status', ProviderIncident::RESOLVED)
            ->where('resolved_at', '>=', now()->subDays(14))
            ->orderByDesc('resolved_at')
            ->limit(30)
            ->get();

        $lastProblem = ProviderIncident::query()
            ->selectRaw('service, max(last_seen_at) as last_seen')
            ->groupBy('service')
            ->pluck('last_seen', 'service');

        $providers = collect(ProviderHealth::PROVIDERS)->map(function (string $purpose, string $service) use ($open, $lastProblem) {
            $mine = $open->where('service', $service);

            return [
                'service' => $service,
                'purpose' => $purpose,
                'problem' => $mine->isNotEmpty(),
                'problems' => $mine->pluck('kind')->unique()->map(fn ($kind) => ProviderHealth::LABELS[$kind] ?? $kind)->values(),
                'last_problem_at' => $lastProblem[$service] ?? null,
            ];
        })->values();

        $row = fn (ProviderIncident $i) => [
            'id' => $i->id,
            'service' => $i->service,
            'kind' => $i->kind,
            'kind_label' => ProviderHealth::LABELS[$i->kind] ?? $i->kind,
            'message' => $i->message,
            'http_status' => $i->http_status,
            'endpoint' => $i->endpoint,
            'reference' => $i->reference,
            'account_id' => $i->account_id,
            'occurrences' => $i->occurrences,
            'first_seen_at' => $i->first_seen_at?->toIso8601String(),
            'last_seen_at' => $i->last_seen_at?->toIso8601String(),
            'resolved_at' => $i->resolved_at?->toIso8601String(),
        ];

        return Inertia::render('admin/ProviderHealth', [
            'providers' => $providers,
            'open' => $open->map($row)->values(),
            'recent' => $recent->map($row)->values(),
        ]);
    }

    public function resolve(int $id): RedirectResponse
    {
        $incident = ProviderIncident::query()->findOrFail($id);
        ProviderHealth::resolve($incident);

        return back()->with('success', "{$incident->service}: marked as fixed.");
    }

    public function resolveAll(): RedirectResponse
    {
        ProviderIncident::query()->open()->get()->each(fn (ProviderIncident $i) => ProviderHealth::resolve($i));

        return back()->with('success', 'All problems marked as fixed. They come back if a service fails again.');
    }

    public function clearHistory(): RedirectResponse
    {
        ProviderIncident::query()->where('status', ProviderIncident::RESOLVED)->delete();

        return back()->with('success', 'Fixed problems cleared.');
    }
}
