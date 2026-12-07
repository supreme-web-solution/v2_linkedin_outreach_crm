<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Models\V2Product;
use App\Models\V2ProductTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LicenseSignupTest extends TestCase
{
    use RefreshDatabase;

    public static function pages(): array
    {
        return [
            'fe' => ['/auth/fe'],
            'bundle' => ['/auth/bundle-access'],
            'reseller' => ['/auth/reseller-access'],
        ];
    }

    private function form(string $email): array
    {
        return ['name' => 'Visitor', 'email' => $email, 'password' => 'visitor-password'];
    }

    private function sale(?User $user, string $email, array $entitlements, string $type = 'SALE'): void
    {
        $productId = 'p-'.implode('-', $entitlements);
        V2Product::query()->updateOrCreate(['product_id' => $productId], ['name' => $productId, 'entitlements' => $entitlements]);

        V2ProductTransaction::query()->create([
            'user_id' => $user?->id,
            'product_id' => $productId,
            'transaction_id' => 'receipt-'.$productId,
            'transaction_type' => $type,
            'payload' => ['ccustemail' => $email],
        ]);
    }

    #[DataProvider('pages')]
    public function test_nothing_is_given_without_a_purchase(string $page): void
    {
        $this->post($page, $this->form('stranger@example.com'))->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'stranger@example.com']);
    }

    #[DataProvider('pages')]
    public function test_an_existing_account_cannot_be_taken_over(string $page): void
    {
        $victim = User::factory()->create(['name' => 'Owner', 'entitlements' => ['FE']]);
        // Even one with real purchases behind it.
        $this->sale($victim, $victim->email, ['FE', 'Bundle', 'Reseller']);

        $this->post($page, $this->form($victim->email))->assertSessionHasErrors('email');
        $this->actingAs(User::factory()->create())->post($page, $this->form($victim->email))->assertSessionHasErrors('email');

        $victim->refresh();
        $this->assertSame('Owner', $victim->name);
        $this->assertTrue(Hash::check('password', $victim->password));
        $this->assertSame(['FE'], $victim->entitlements);
    }

    public function test_a_signed_in_buyer_gets_only_what_they_bought(): void
    {
        $buyer = User::factory()->create(['entitlements' => []]);
        $this->sale($buyer, $buyer->email, ['FE']);

        $this->actingAs($buyer)->post('/auth/bundle-access', $this->form($buyer->email))
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $this->assertSame(['FE'], $buyer->refresh()->entitlements);
        $this->assertTrue(Hash::check('password', $buyer->password));

        $this->post('/auth/reseller-access', $this->form($buyer->email));
        $this->assertSame(['FE'], $buyer->refresh()->entitlements);
    }

    public function test_a_refunded_sale_gives_nothing(): void
    {
        $buyer = User::factory()->create(['entitlements' => []]);
        $this->sale($buyer, $buyer->email, ['FE']);
        $this->sale($buyer, $buyer->email, ['FE'], 'RFND');

        $this->actingAs($buyer)->post('/auth/fe', $this->form($buyer->email))->assertSessionHasErrors('email');

        $this->assertSame([], $buyer->refresh()->entitlements);
    }

    public function test_a_recorded_sale_without_an_account_can_be_activated(): void
    {
        $this->sale(null, 'buyer@example.com', ['FE']);

        $this->post('/auth/fe', $this->form('buyer@example.com'))->assertRedirect(route('login'));

        $this->assertSame(['FE'], User::query()->where('email', 'buyer@example.com')->firstOrFail()->entitlements);
    }
}
