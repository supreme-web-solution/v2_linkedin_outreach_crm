<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AppErrorLog;
use App\V2\Outreach\OutreachChannelRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminErrorLogWebController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $source = trim((string) $request->query('source', ''));

        $query = AppErrorLog::query()
            ->with(['user:id,name,email'])
            ->latest('last_seen_at')
            ->latest('id');

        if ($source !== '') {
            $query->where('source', $source);
        }

        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('activity', 'like', $like)
                    ->orWhere('title', 'like', $like)
                    ->orWhere('detail', 'like', $like)
                    ->orWhere('error_type', 'like', $like)
                    ->orWhere('channel', 'like', $like)
                    ->orWhere('endpoint', 'like', $like)
                    ->orWhere('account_id', 'like', $like)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like));
            });
        }

        $logs = $query->paginate(30)->withQueryString()->through(fn (AppErrorLog $log) => [
            'id' => $log->id,
            'source' => $log->source,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'email' => $log->user->email,
            ] : null,
            'organization_id' => $log->organization_id,
            'activity' => $log->activity,
            'page' => $log->page,
            'channel' => $log->channel,
            'channel_label' => $log->channel ? OutreachChannelRegistry::channelLabel($log->channel) : null,
            'account_id' => $log->account_id,
            'status' => $log->status,
            'error_type' => $log->error_type,
            'title' => $log->title,
            'detail' => $log->detail,
            'endpoint' => $log->endpoint,
            'reference' => $log->reference,
            'occurrences' => $log->occurrences,
            'first_seen_at' => $log->created_at?->toIso8601String(),
            'last_seen_at' => $log->last_seen_at?->toIso8601String(),
        ]);

        return Inertia::render('admin/ErrorLog', [
            'logs' => $logs,
            'sources' => AppErrorLog::query()->distinct()->orderBy('source')->pluck('source'),
            'filters' => ['q' => $q, 'source' => $source],
            'keepDays' => AppErrorLog::KEEP_DAYS,
        ]);
    }

    /** Empties the log, so only new errors show from here on. */
    public function destroy(): RedirectResponse
    {
        AppErrorLog::query()->delete();

        return redirect()->route('admin.error-log')->with('success', 'Error log cleared.');
    }
}
