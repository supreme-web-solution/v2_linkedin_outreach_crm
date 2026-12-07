<?php

namespace Tests\Feature\WhiteLabel;

use App\Mail\CallReminderProspectMail;
use App\Models\V2TeamInvite;
use App\V2\WhiteLabel\BrandContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

class BrandHostTest extends WhiteLabelTestCase
{
    public function test_verified_domain_shows_the_brand_and_theme(): void
    {
        $this->brand($this->reseller(), attributes: ['login_heading' => 'Welcome to Acme', 'appearance' => 'dark', 'support_email' => 'help@acme.com']);

        $response = $this->get('https://app.acme.com/login')->assertOk();

        $response->assertSee('--brand: #aa1155', false)
            ->assertSee('data-app-name="Acme"', false)
            ->assertSee('data-default-appearance="dark"', false)
            ->assertDontSee('/favicon.svg', false)
            ->assertDontSee('auth-og.png', false);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('name', 'Acme')
            ->where('brand.loginHeading', 'Welcome to Acme')
            ->where('brand.supportEmail', 'help@acme.com')
            ->where('brand.poweredBy', 'Platform'));
    }

    public function test_powered_by_can_be_hidden(): void
    {
        $this->brand($this->reseller(), attributes: ['hide_powered_by' => true]);

        $this->get('https://app.acme.com/login')
            ->assertInertia(fn (Assert $page) => $page->where('brand.poweredBy', null));
    }

    public function test_platform_and_unknown_hosts_keep_the_default_brand(): void
    {
        $this->brand($this->reseller());

        foreach (['https://app.platform.com/login', 'https://someone-else.com/login'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('--brand:', false)
                ->assertInertia(fn (Assert $page) => $page->where('name', 'Platform')->where('brand', null));
        }
    }

    public function test_an_unproven_domain_is_not_served_as_the_brand(): void
    {
        $this->brand($this->reseller(), attributes: ['verified_domain' => null]);

        $this->get('https://app.acme.com/login')->assertInertia(fn (Assert $page) => $page->where('brand', null));
    }

    public function test_brand_stops_when_the_owner_loses_white_label_access(): void
    {
        $owner = $this->reseller();
        $this->brand($owner);
        $owner->forceFill(['entitlements' => ['FE', 'Reseller', 'Bundle']])->save();

        $this->get('https://app.acme.com/login')->assertInertia(fn (Assert $page) => $page->where('brand', null));
    }

    public function test_strict_mode_refuses_unknown_hosts_but_not_health_checks(): void
    {
        config(['whitelabel.strict_hosts' => 'true']);

        $this->get('https://attacker.com/login')->assertNotFound();
        $this->get('https://attacker.com/up')->assertOk();
        $this->get('https://app.platform.com/login')->assertOk();
    }

    public function test_tab_icon_is_never_empty(): void
    {
        $this->brand($this->reseller());

        // No icon or logo uploaded: the brand's first letter on its colour.
        $this->get('https://app.acme.com/login')
            ->assertSee('<link rel="icon" href="data:image/svg+xml,', false)
            ->assertSee(rawurlencode('fill="#aa1155"'), false)
            ->assertSee(rawurlencode('>A</text>'), false);
    }

    public function test_forwarded_host_header_cannot_pick_a_brand(): void
    {
        $this->brand($this->reseller());

        $this->get('https://app.platform.com/login', ['X-Forwarded-Host' => 'app.acme.com'])
            ->assertInertia(fn (Assert $page) => $page->where('brand', null));
    }

    public function test_platform_only_routes_are_closed_on_a_customer_domain(): void
    {
        $this->brand($this->reseller());

        $this->get('https://app.acme.com/create-reseller')->assertNotFound();
        $this->get('https://app.acme.com/auth/bundle-access')->assertNotFound();
        $this->post('https://app.acme.com/unipile/callback')->assertNotFound();
        $this->postJson('https://app.acme.com/api/v2/auth/login')->assertNotFound();
        $this->get('https://app.acme.com/register')->assertNotFound();
        $this->get('https://app.platform.com/register')->assertOk();
    }

    public function test_admin_pages_follow_who_owns_the_domain(): void
    {
        $admin = $this->account(['FE'], ['is_platform_admin' => true]);
        $customer = $this->reseller();
        $this->brand($customer);
        $this->brand($admin, 'app.house.com');

        $this->actingAs($admin)->get('https://app.acme.com/admin/users')->assertNotFound();

        $this->actingAs($admin)->get('https://app.house.com/admin/users')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('showAdminPages', true));

        $this->post("https://app.house.com/admin/users/{$customer->id}/impersonate")->assertSessionHas('error');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_only_the_brands_own_people_can_sign_in(): void
    {
        $owner = $this->reseller();
        $this->brand($owner);
        $client = $this->account(attributes: ['created_by' => $owner->id]);
        $stranger = $this->account();

        $this->post('https://app.acme.com/login', ['email' => $stranger->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('https://app.acme.com/login', ['email' => $client->email, 'password' => 'password'])
            ->assertRedirect('https://app.acme.com/dashboard');
        $this->assertAuthenticatedAs($client);
    }

    public function test_one_brand_cannot_use_anothers_domain(): void
    {
        $first = $this->reseller();
        $second = $this->reseller();
        $this->brand($first);
        $this->brand($second, 'app.other.com', ['brand_name' => 'Other']);
        $client = $this->account(attributes: ['created_by' => $first->id]);

        // Even with a session (or remember cookie) already established.
        $this->actingAs($client)->get('https://app.other.com/settings/profile')
            ->assertRedirect('https://app.other.com/login');
        $this->assertGuest();

        $this->actingAs($client)->get('https://app.acme.com/settings/profile')->assertOk();
    }

    public function test_invited_teammates_can_register_but_others_cannot(): void
    {
        $owner = $this->reseller();
        $this->brand($owner);
        V2TeamInvite::query()->create([
            'organization_id' => $owner->current_organization_id,
            'inviter_user_id' => $owner->id,
            'invitee_email' => 'mate@example.com',
            'token' => 'invite-token',
            'status' => 'pending',
        ]);
        $form = ['name' => 'New', 'password' => 'password', 'password_confirmation' => 'password'];

        $this->post('https://app.acme.com/register', [...$form, 'email' => 'nobody@example.com'])
            ->assertSessionHasErrors('email');
        $this->post('https://app.acme.com/register', [...$form, 'email' => 'mate@example.com'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'mate@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'nobody@example.com']);
    }

    public function test_password_reset_link_points_at_the_persons_own_domain(): void
    {
        Notification::fake();
        $owner = $this->reseller();
        $this->brand($owner);
        $client = $this->account(attributes: ['created_by' => $owner->id]);
        $stranger = $this->account();

        $check = function ($user, string $host): void {
            Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, $host) {
                // The link is built while the brand is applied, as when it is really sent.
                $url = app(BrandContext::class)->runFor($user, fn () => $notification->toMail($user)->actionUrl);

                return str_starts_with($url, "https://{$host}/reset-password/");
            });
        };

        $this->post('https://app.platform.com/forgot-password', ['email' => $client->email]);
        $check($client, 'app.acme.com');

        $this->post('https://app.platform.com/forgot-password', ['email' => $stranger->email]);
        $check($stranger, 'app.platform.com');
    }

    public function test_email_carries_the_brand_name_and_reply_address(): void
    {
        $owner = $this->reseller();
        $this->brand($owner, attributes: ['support_email' => 'help@acme.com']);
        $context = app(BrandContext::class);

        $context->runFor($owner, fn () => Mail::to('p@example.com')->send(new CallReminderProspectMail('P', 'Host', 'See you')));

        $message = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame('Acme', $message->getFrom()[0]->getName());
        $this->assertSame('help@acme.com', $message->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('Acme', $message->getHtmlBody());
        $this->assertStringNotContainsString('Platform', $message->getHtmlBody());
        // And the app goes back to being itself.
        $this->assertSame('Platform', config('app.name'));
        $this->assertNull($context->current());
    }

    public function test_provider_callbacks_stay_on_the_platform_domain(): void
    {
        $brand = $this->brand($this->reseller());
        $context = app(BrandContext::class);
        $context->apply($brand);

        $request = \Illuminate\Http\Request::create('https://app.acme.com/integrations');

        $this->assertSame('https://app.platform.com', $context->callbackBaseUrl($request));
    }

    public function test_booking_pages_do_not_cross_brands(): void
    {
        $first = $this->reseller();
        $this->brand($first);
        $stranger = $this->account();
        \App\Models\V2Call::query()->create([
            'user_id' => $stranger->id,
            'organization_id' => $stranger->current_organization_id,
            'prospect_name' => 'Someone',
            'status' => 'pending',
            'meta' => ['booking_token' => 'tok-123'],
        ]);
        $this->mock(\App\V2\Services\CallCalendarService::class, function ($mock) use ($stranger) {
            $mock->shouldReceive('findCallByBookingToken')->andReturn(\App\Models\V2Call::query()->where('user_id', $stranger->id)->first());
            $mock->shouldReceive('isAvailable')->andReturn(true);
        });

        $this->get('https://app.acme.com/book/tok-123')->assertNotFound();
    }
}
