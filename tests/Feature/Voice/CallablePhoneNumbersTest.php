<?php

namespace Tests\Feature\Voice;

use App\Models\User;
use App\Models\V2OutreachImportLead;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Outreach\OutreachImportListService;
use App\V2\Voice\VoiceLeadSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A number saved with its country code stays callable: the "+" is kept when it is stored. */
class CallablePhoneNumbersTest extends TestCase
{
    use RefreshDatabase;

    public function test_plus_is_kept_for_numbers_with_a_country_code(): void
    {
        $provider = (new \ReflectionClass(UnipileProvider::class))->newInstanceWithoutConstructor();

        $this->assertSame('+2348031234567', $provider->callablePhone('+234 803 123 4567'));
        $this->assertSame('+14155550132', $provider->callablePhone('+1 (415) 555-0132'));
        $this->assertSame('+2348031234567', $provider->callablePhone('002348031234567'));
    }

    public function test_numbers_without_a_country_code_are_not_guessed(): void
    {
        $provider = (new \ReflectionClass(UnipileProvider::class))->newInstanceWithoutConstructor();

        $this->assertSame('08031234567', $provider->callablePhone('0803 123 4567'));
        $this->assertSame('', $provider->callablePhone('call me'));
    }

    public function test_spreadsheet_import_keeps_the_plus_and_the_ai_caller_can_use_it(): void
    {
        $user = User::factory()->create();
        app(OutreachImportListService::class)->createFromRows($user, 'Eval list', ['full_name', 'phone'], [
            ['Typed with plus', '+234 803 123 4567'],
            ['No code', '0803 123 4567'],
        ]);

        $stored = V2OutreachImportLead::query()->orderBy('id')->pluck('phone')->all();
        $this->assertSame(['+2348031234567', '08031234567'], $stored);

        $lists = app(VoiceLeadSource::class)->lists($user->id)['lists'];
        $this->assertSame(1, $lists[0]['ready']);
        $this->assertSame(1, $lists[0]['no_code']);
    }
}
