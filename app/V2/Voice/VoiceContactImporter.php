<?php

namespace App\V2\Voice;

use App\Models\VoiceContact;

class VoiceContactImporter
{
    /** A consent_status column with one of these marks the person as not to be called. */
    private const REFUSALS = ['revoked', 'opted_out', 'do_not_call'];

    /**
     * Import rows (name, phone, company, job_title, country, timezone, email).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, invalid: int, contact_ids: list<int>}
     */
    public function import(int $userId, int $organizationId, array $rows, string $source = 'csv'): array
    {
        $result = ['created' => 0, 'updated' => 0, 'invalid' => 0, 'contact_ids' => []];

        foreach ($rows as $row) {
            $row = array_change_key_case(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row), CASE_LOWER);
            $phone = $this->normalizePhone((string) ($row['phone'] ?? $row['phone_number'] ?? ''));
            if ($phone === null) {
                $result['invalid']++;

                continue;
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

            // An import can stop calls to someone. It never switches them back on.
            if (in_array(strtolower((string) ($row['consent_status'] ?? '')), self::REFUSALS, true)) {
                $contact->do_not_call = true;
                $contact->consent_status = 'revoked';
            }
            $contact->user_id ??= $userId;
            $email = trim((string) ($row['email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $contact->meta = array_merge((array) $contact->meta, ['email' => $email]);
            }
            $contact->save();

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
            // A spreadsheet can drop the "+" from a number that already has its country code.
            return VoiceCountryCodes::withCountryCode($digits);
        }
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[1-9]\d{6,14}$/', $digits) ? '+'.$digits : null;
    }
}
