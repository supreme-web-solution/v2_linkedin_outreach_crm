<?php

namespace Tests\Feature\AiCalling;

use App\Models\User;
use App\Models\V2Organization;
use App\Models\VoiceAgent;
use App\Models\VoiceCampaign;
use App\Models\VoiceContact;
use App\Models\VoicePhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ContactFileUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private VoiceCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('billing.require_entitlement', false);

        $this->user = User::factory()->create();
        $org = V2Organization::query()->create(['name' => 'Org', 'slug' => 'org-upload', 'status' => 'active']);
        $this->user->forceFill(['current_organization_id' => $org->id])->save();

        $agent = VoiceAgent::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $org->id, 'name' => 'S', 'business_name' => 'B',
            'status' => 'published', 'version' => 1, 'provider_agent_id' => 'agent_1',
        ]);
        $number = VoicePhoneNumber::query()->create(['organization_id' => $org->id, 'e164' => '+441234567890', 'status' => 'active']);
        $this->campaign = VoiceCampaign::query()->create([
            'user_id' => $this->user->id, 'organization_id' => $org->id, 'agent_id' => $agent->id,
            'phone_number_id' => $number->id, 'name' => 'Upload test', 'status' => 'draft', 'timezone' => 'UTC',
        ]);
    }

    public function test_an_excel_file_adds_its_people_to_the_campaign(): void
    {
        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->fromArray([['name', 'phone', 'company'], ['Sarah Mitchell', '', 'Brightline'], ['Daniel Tremblay', '', 'Northwind']]);
        // No "+" in the file, as in the template: the app adds it.
        $ws->setCellValueExplicit('B2', '447911123456', DataType::TYPE_STRING);
        $ws->setCellValueExplicit('B3', '14165550132', DataType::TYPE_STRING);

        $path = sys_get_temp_dir().'/contacts-'.uniqid().'.xlsx';
        (new Xlsx($sheet))->save($path);
        $file = new UploadedFile($path, 'contacts.xlsx', null, null, true);

        $this->actingAs($this->user)
            ->post("/ai-calling/campaigns/{$this->campaign->id}/contacts", ['file' => $file])
            ->assertSessionHas('success', '2 added, 0 updated, 0 invalid.');

        $this->assertSame(2, VoiceContact::query()->where('organization_id', $this->campaign->organization_id)->count());
        $this->assertDatabaseHas('voice_contacts', ['phone_e164' => '+447911123456', 'name' => 'Sarah Mitchell']);
        @unlink($path);
    }

    public function test_a_local_number_without_a_country_code_is_still_rejected(): void
    {
        $this->actingAs($this->user)
            ->post("/ai-calling/campaigns/{$this->campaign->id}/contacts", [
                'csv' => "name,phone\nSarah,07911123456\n",
            ])
            ->assertSessionHas('success', '0 added, 0 updated, 1 invalid.');
    }

    public function test_pasted_csv_still_works(): void
    {
        $this->actingAs($this->user)
            ->post("/ai-calling/campaigns/{$this->campaign->id}/contacts", [
                'csv' => "name,phone\nSarah,+447911123456\n",
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('voice_contacts', ['phone_e164' => '+447911123456']);
    }
}
