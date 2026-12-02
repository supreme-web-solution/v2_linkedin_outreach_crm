<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\V2ProviderEvent;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every event the messaging service sends us is stored in the database. This page reads them,
 * so the application log does not have to carry a line per event.
 */
class AdminWebhookEventsWebController extends Controller
{
    public const KEEP_DAYS = 14;

    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $type = trim((string) $request->query('type', ''));
        $state = trim((string) $request->query('state', ''));

        $query = V2ProviderEvent::query()->with('user:id,name,email')->latest('id');

        if ($type !== '') {
            $query->where('event_type', $type);
        }
        if ($state === 'pending') {
            $query->whereNull('processed_at');
        } elseif ($state === 'processed') {
            $query->whereNotNull('processed_at');
        }
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('event_id', 'like', $like)
                    ->orWhere('event_type', 'like', $like)
                    ->orWhere('payload', 'like', $like)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like));
            });
        }

        $events = $query->paginate(30)->withQueryString()->through(fn (V2ProviderEvent $event) => [
            'id' => $event->id,
            'event_id' => $event->event_id,
            'event_type' => $event->event_type,
            'user' => $event->user ? ['id' => $event->user->id, 'name' => $event->user->name, 'email' => $event->user->email] : null,
            'account_id' => data_get($event->payload, 'account_id') ?? data_get($event->payload, 'data.account_id'),
            'processed_at' => $event->processed_at?->toIso8601String(),
            'received_at' => $event->created_at?->toIso8601String(),
            'payload' => json_encode($event->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        return Inertia::render('admin/WebhookEvents', [
            'events' => $events,
            'types' => V2ProviderEvent::query()->distinct()->orderBy('event_type')->pluck('event_type')->all(),
            'filters' => ['q' => $q, 'type' => $type, 'state' => $state],
            'keepDays' => self::KEEP_DAYS,
        ]);
    }
}
