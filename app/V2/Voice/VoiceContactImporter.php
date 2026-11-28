<?php

namespace App\V2\Voice;

use App\Models\VoiceConsentEvent;
use App\Models\VoiceContact;

class VoiceContactImporter
{
    /**
     * Import rows (name, phone, company, job_title, country, timezone, consent_status,
     * consent_source, consent_evidence). Consent is only trusted when evidence is supplied;
     * otherwise the contact is stored as "unknown" and can never be called.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, invalid: int, no_consent: int, contact_ids: list<int>}
     */
    public function import(int $userId, int $organizationId, array $rows, string $source = 'csv'): array
    {
        $result = ['created' => 0, 'updated' => 0, 'invalid' => 0, 'no_consent' => 0, 'contact_ids' => []];

        foreach ($rows as $row) {
            $row = array_change_key_case(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row), CASE_LOWER);
            $phone = $this->normalizePhone((string) ($row['phone'] ?? $row['phone_number'] ?? ''));
            if ($phone === null) {
                $result['invalid']++;

                continue;
            }

            $status = (string) ($row['consent_status'] ?? 'unknown');
            $evidence = trim((string) ($row['consent_evidence'] ?? ''));
            if (! in_array($status, ['opted_in', 'callback_requested'], true) || $evidence === '') {
                $status = 'unknown';
                $result['no_consent']++;
            }

            $contact = VoiceContact::query()->firstOrNew(['organization_id' => $organizationId, 'phone_e164' => $phone]);
            $isNew = ! $contact->exists;

            $contact->fill(array_filter([
                'user_id' => $userId,
                'name' => $row['name'] ?? null,
                'company' => $row['company'] ?? null,
                'job_title' => $row['job_title'] ?? null,
                'country' => isset($row['country']) ? strtoupper(substr((string) $row['country'], 0, 2)) : null,
                'timezone' => $row['timezone'] ?? null,
                'source' => $source,
            ], fn ($v) => $v !== null && $v !== ''));

            // Never downgrade or re-enable: revoked/do-not-call contacts stay blocked on re-import.
            if (! $contact->do_not_call && $contact->consent_status !== 'revoked' && $status !== 'unknown') {
                $contact->consent_status = $status;
                $contact->consent_source = (string) ($row['consent_source'] ?? $source);
                $contact->consent_evidence = $evidence;
                $contact->consent_at = now();
            }
            $contact->user_id ??= $userId;
            $email = trim((string) ($row['email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $contact->meta = array_merge((array) $contact->meta, ['email' => $email]);
            }
            $contact->save();

            if ($status !== 'unknown' && ! $contact->do_not_call) {
                VoiceConsentEvent::query()->create([
                    'contact_id' => $contact->id,
                    'status' => $status,
                    'source' => $contact->consent_source,
                    'purpose' => 'ai_calling',
                    'evidence' => $evidence,
                    'recorded_at' => now(),
                ]);
            }

            $isNew ? $result['created']++ : $result['updated']++;
            $result['contact_ids'][] = $contact->id;
        }

        return $result;
    }

    public function normalizePhone(string $raw): ?string
    {
        // "+44 (0)7911…" writes the local zero beside the country code; it is not dialled.
        $raw = str_replace('(0)', '', trim($raw));
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (! str_starts_with($raw, '+') && ! str_starts_with($raw, '00')) {
            return null; // require an explicit country code; we never guess
        }
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[1-9]\d{6,14}$/', $digits) ? '+'.$digits : null;
    }
}
