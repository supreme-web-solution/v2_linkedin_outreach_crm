<?php

namespace Tests\Feature\V2;

use App\Models\User;
use App\Models\V2ContentPost;
use App\Models\V2IntegrationAccount;
use App\Models\V2Organization;
use App\Models\V2OrganizationUser;
use App\V2\Services\CloudinaryMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContentPostPublishTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private V2IntegrationAccount $account;

    private V2ContentPost $post;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.unipile.mock' => false,
            'services.unipile.api_key' => 'test-key',
            'services.unipile.base_url' => 'https://api.unipile.test/v2',
        ]);

        $this->user = User::factory()->create();
        $org = V2Organization::query()->create([
            'name' => 'Publish Org',
            'slug' => 'publish-org-'.uniqid(),
            'owner_id' => $this->user->id,
        ]);
        V2OrganizationUser::query()->create([
            'organization_id' => $org->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
        $this->user->forceFill(['current_organization_id' => $org->id])->save();

        $this->account = V2IntegrationAccount::query()->create([
            'user_id' => $this->user->id,
            'organization_id' => $org->id,
            'provider' => 'linkedin',
            'provider_account_id' => 'acc_test123',
            'status' => 'active',
        ]);

        $this->post = V2ContentPost::query()->create([
            'user_id' => $this->user->id,
            'organization_id' => $org->id,
            'provider' => 'linkedin',
            'content' => 'AI is changing marketing.',
            'status' => 'draft',
            'meta' => ['ai_image_url' => 'https://res.cloudinary.com/demo/image/upload/v1/ai.png'],
        ]);
    }

    public function test_a_large_generated_image_is_shrunk_and_never_written_to_the_log(): void
    {
        $png = $this->noisyPng();
        $this->assertGreaterThan(1_000_000, strlen($png));
        $this->image($png);
        Http::fake(['api.unipile.test/*' => Http::response(['object' => 'Post', 'id' => 'post_1'], 201)]);

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->publish()->assertRedirect(route('content'))->assertSessionHas('success');

        $this->assertSame('published', $this->post->refresh()->status);
        Http::assertSent(function (Request $request) use ($png): bool {
            $file = $request['attachments'][0];

            return $file['content_type'] === 'image/jpeg'
                && $file['filename'] === 'ai-image.jpg'
                && strlen(base64_decode($file['content'])) < strlen($png);
        });
        $this->assertLessThan(5000, max(array_map('strlen', $logged)));
    }

    public function test_a_refused_post_explains_why_instead_of_crashing(): void
    {
        $this->image('not-an-image');
        Http::fake(['api.unipile.test/*' => Http::response([
            'type' => 'provider/insufficient_permissions',
            'title' => 'Restricted',
        ], 403)]);

        $this->publish()->assertRedirect(route('content'))->assertSessionHas('error');

        $this->post->refresh();
        $this->assertSame('failed', $this->post->status);
        $this->assertStringContainsString('restricted', $this->post->meta['publish_error']);
        $this->assertSame('active', $this->account->refresh()->status);
    }

    public function test_a_signed_out_account_is_flagged_for_reconnect(): void
    {
        $this->image('not-an-image');
        Http::fake(['api.unipile.test/*' => Http::response(['type' => 'provider/invalid_authorization'], 401)]);

        $this->publish()->assertRedirect(route('content'))->assertSessionHas('error');

        $this->assertSame('disconnected', $this->account->refresh()->status);
        $this->assertStringContainsString('Reconnect', $this->post->refresh()->meta['publish_error']);
    }

    public function test_a_timeout_warns_to_check_linkedin_before_retrying(): void
    {
        $this->image('not-an-image');
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->publish()->assertRedirect(route('content'))->assertSessionHas('error');

        $this->assertStringContainsString('Check your profile', $this->post->refresh()->meta['publish_error']);
        Http::assertSentCount(0);
    }

    public function test_an_unconfirmed_post_cannot_be_published_twice(): void
    {
        $this->image('not-an-image');
        Http::fake(['api.unipile.test/*' => Http::response(['object' => 'PostDraft', 'id' => 'draft_1'], 202)]);

        $this->publish()->assertRedirect(route('content'))->assertSessionHas('success');
        $this->assertSame('ready_to_publish', $this->post->refresh()->status);

        $this->publish()->assertSessionHasErrors('post');
        Http::assertSentCount(1);
    }

    private function publish()
    {
        return $this->actingAs($this->user)->post("/content/{$this->post->id}/publish");
    }

    private function image(string $binary): void
    {
        $this->mock(CloudinaryMediaService::class, fn ($mock) => $mock->shouldReceive('download')->andReturn($binary));
    }

    /** Random pixels do not compress, so this is as heavy as a generated photo. */
    private function noisyPng(): string
    {
        $image = imagecreatetruecolor(800, 800);
        for ($x = 0; $x < 800; $x++) {
            for ($y = 0; $y < 800; $y++) {
                imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
