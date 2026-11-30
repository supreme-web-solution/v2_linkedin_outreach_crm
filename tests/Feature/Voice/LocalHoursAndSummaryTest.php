<?php

namespace Tests\Feature\Voice;

use App\Models\Audience;
use App\Models\AudienceList;
use App\Models\User;
use App\V2\Voice\VoiceLeadSource;
use App\V2\Voice\VoiceTimezone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalHoursAndSummaryTest extends TestCase
{
    use RefreshDatabase;

    public static function zones(): array
    {
        return [
            'Nigeria' => ['+2348031234567', 'Africa/Lagos'],
            'UK' => ['+447911123456', 'Europe/London'],
            'Kenya' => ['+254712345678', 'Africa/Nairobi'],
            // Longest code first: 971 is the UAE, not a 9-prefixed country.
            'UAE' => ['+971501234567', 'Asia/Dubai'],
        ];
    }

    #[DataProvider('zones')]
    public function test_time_zone_comes_from_the_country_code(string $number, string $zone): void
    {
        $this->assertSame($zone, VoiceTimezone::fromPhone($number));
    }

    public function test_countries_with_several_zones_are_not_guessed(): void
    {
        $this->assertNull(VoiceTimezone::fromPhone('+14155550132'), 'US and Canada share +1');
        $this->assertNull(VoiceTimezone::fromPhone('+61412345678'), 'Australia has several zones');
    }

    public function test_summary_counts_people_who_can_be_called_now(): void
    {
        $user = User::factory()->create();
        Audience::create(['audience_name' => 'A', 'audience_id' => 'aud-1', 'audience_type' => 'people', 'user_id' => $user->id]);
        AudienceList::create(['audience_id' => 'aud-1', 'con_first_name' => 'Ready', 'con_phone' => '+2348031234567', 'con_public_identifier' => 'r']);
        AudienceList::create(['audience_id' => 'aud-1', 'con_first_name' => 'No code', 'con_phone' => '08031234567', 'con_public_identifier' => 'n']);
        AudienceList::create(['audience_id' => 'aud-1', 'con_first_name' => 'No number', 'con_public_identifier' => 'x']);

        $summary = app(VoiceLeadSource::class)->summary($user->id);

        $this->assertSame(['total' => 3, 'ready' => 1, 'no_code' => 1, 'without_number' => 1], $summary);
    }
}
