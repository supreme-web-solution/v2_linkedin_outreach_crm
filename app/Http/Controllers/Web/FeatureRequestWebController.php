<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\FeatureRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class FeatureRequestWebController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(FeatureRequest::TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'details' => ['required', 'string', 'max:5000'],
        ]);

        $user = $request->user();
        // Saved first, so a mail problem never loses a request.
        $idea = FeatureRequest::create([...$data, 'user_id' => $user->id]);
        $this->notifyAdmins($idea, $user);

        return back()->with('success', 'Thank you. Your request has been sent to our team.');
    }

    /** Platform admin: everything customers have asked for. */
    public function index(): Response
    {
        return Inertia::render('admin/FeatureRequests', [
            'requests' => FeatureRequest::query()->with('user:id,name,email')->latest('id')->paginate(20)
                ->through(fn (FeatureRequest $idea) => [
                    'id' => $idea->id,
                    'type' => $idea->type,
                    'title' => $idea->title,
                    'details' => $idea->details,
                    'name' => $idea->user?->name,
                    'email' => $idea->user?->email,
                    'createdAt' => $idea->created_at?->toIso8601String(),
                ]),
        ]);
    }

    private function notifyAdmins(FeatureRequest $idea, User $user): void
    {
        $admins = User::query()->where('is_platform_admin', true)->pluck('email')
            ->merge(config('billing.platform_admin_emails', []))
            ->map(fn (string $email) => strtolower($email))
            ->unique()->values()->all();

        if ($admins === []) {
            return;
        }

        try {
            Mail::raw(
                "{$user->name} ({$user->email}) sent a request.\n\n{$idea->type}: {$idea->title}\n\n{$idea->details}",
                fn (Message $message) => $message->to($admins)->replyTo($user->email)->subject('Feature request: '.$idea->title),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
