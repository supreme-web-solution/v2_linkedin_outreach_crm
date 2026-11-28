<?php

namespace App\V2\Voice;

use App\Models\User;
use App\Models\VoiceAuditLog;
use App\Models\VoiceCallSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One place to record what happened in AI Calling: a database audit trail the
 * customer can see, plus a dedicated `ai_calling` log file for operators.
 * Recording must never break a call flow, so failures here are swallowed.
 */
class VoiceAudit
{
    /** @param array<string, mixed> $meta */
    public function user(?User $user, int $orgId, string $action, string $summary, ?string $entityType = null, ?int $entityId = null, array $meta = [], string $severity = 'info'): void
    {
        $this->write($orgId, $user?->id, 'user', $action, $summary, $entityType, $entityId, $meta, $severity, request()?->ip());
    }

    /** @param array<string, mixed> $meta */
    public function system(int $orgId, string $action, string $summary, ?string $entityType = null, ?int $entityId = null, array $meta = [], string $severity = 'info'): void
    {
        $this->write($orgId, null, 'system', $action, $summary, $entityType, $entityId, $meta, $severity, null);
    }

    /** @param array<string, mixed> $meta */
    public function forSession(VoiceCallSession $session, string $action, string $summary, array $meta = [], string $severity = 'info'): void
    {
        $this->system((int) $session->organization_id, $action, $summary, 'call_session', $session->id, $meta + ['campaign_id' => $session->campaign_id], $severity);
    }

    /** @param array<string, mixed> $meta */
    private function write(int $orgId, ?int $userId, string $actor, string $action, string $summary, ?string $entityType, ?int $entityId, array $meta, string $severity, ?string $ip): void
    {
        $context = ['org' => $orgId, 'user' => $userId, 'action' => $action, 'entity' => $entityType.':'.$entityId] + $meta;
        $level = in_array($severity, ['warning', 'error'], true) ? $severity : 'info';

        try {
            Log::channel('ai_calling')->{$level}($summary, $context);
        } catch (Throwable) {
            // logging must not break calling
        }

        if ($orgId <= 0) {
            return;
        }

        try {
            VoiceAuditLog::query()->create([
                'organization_id' => $orgId,
                'user_id' => $userId,
                'actor' => $actor,
                'action' => $action,
                'severity' => $severity,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'summary' => mb_substr($summary, 0, 255),
                'meta' => $meta ?: null,
                'ip' => $ip,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
