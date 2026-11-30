<?php

namespace App\V2\Voice;

/**
 * The time zone a phone number's owner is most likely in, from its country code. Only countries
 * with one time zone are listed. Anywhere else (US, Canada, Australia, Russia, ...) returns null,
 * and the call waits until the person's zone is known: we never guess.
 */
class VoiceTimezone
{
    /** calling code => IANA zone */
    private const BY_CODE = [
        '44' => 'Europe/London', '353' => 'Europe/Dublin', '33' => 'Europe/Paris', '49' => 'Europe/Berlin',
        '34' => 'Europe/Madrid', '39' => 'Europe/Rome', '31' => 'Europe/Amsterdam', '32' => 'Europe/Brussels',
        '41' => 'Europe/Zurich', '43' => 'Europe/Vienna', '351' => 'Europe/Lisbon', '48' => 'Europe/Warsaw',
        '46' => 'Europe/Stockholm', '47' => 'Europe/Oslo', '45' => 'Europe/Copenhagen', '358' => 'Europe/Helsinki',
        '30' => 'Europe/Athens', '90' => 'Europe/Istanbul', '234' => 'Africa/Lagos', '233' => 'Africa/Accra',
        '254' => 'Africa/Nairobi', '256' => 'Africa/Kampala', '255' => 'Africa/Dar_es_Salaam', '27' => 'Africa/Johannesburg',
        '20' => 'Africa/Cairo', '225' => 'Africa/Abidjan', '221' => 'Africa/Dakar', '971' => 'Asia/Dubai',
        '966' => 'Asia/Riyadh', '91' => 'Asia/Kolkata', '92' => 'Asia/Karachi', '880' => 'Asia/Dhaka',
        '65' => 'Asia/Singapore', '60' => 'Asia/Kuala_Lumpur', '63' => 'Asia/Manila', '86' => 'Asia/Shanghai',
        '852' => 'Asia/Hong_Kong', '81' => 'Asia/Tokyo', '82' => 'Asia/Seoul',
    ];

    public static function fromPhone(string $e164): ?string
    {
        $digits = ltrim($e164, '+');
        // Longest match first, so 234 beats 2 and 971 beats 9.
        for ($length = 3; $length >= 1; $length--) {
            $zone = self::BY_CODE[substr($digits, 0, $length)] ?? null;
            if ($zone !== null) {
                return $zone;
            }
        }

        return null;
    }
}
