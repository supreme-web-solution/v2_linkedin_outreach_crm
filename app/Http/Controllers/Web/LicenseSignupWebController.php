<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\V2Product;
use App\Models\V2ProductTransaction;
use App\V2\Services\AuthPageSeoService;
use App\V2\Services\EntitlementService;
use App\V2\Services\UserBootstrapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LicenseSignupWebController extends Controller
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly UserBootstrapService $bootstrap,
        private readonly AuthPageSeoService $authSeo,
    ) {
    }

    public function showFe(): Response
    {
        $this->authSeo->licenseSignup(request(), 'fe');

        return Inertia::render('auth/FeSignup', ['variant' => 'fe']);
    }

    public function showBundle(): Response
    {
        $this->authSeo->licenseSignup(request(), 'bundle');

        return Inertia::render('auth/BundleSignup', ['variant' => 'bundle']);
    }

    public function showReseller(): Response
    {
        $this->authSeo->licenseSignup(request(), 'reseller');

        return Inertia::render('auth/ResellerSignup');
    }

    public function storeFe(Request $request): RedirectResponse
    {
        return $this->store($request, config('billing.bundles.fe', ['FE']), 'FE access activated.');
    }

    public function storeBundle(Request $request): RedirectResponse
    {
        return $this->store($request, config('billing.bundles.enterprise', []), 'Full bundle access activated.');
    }

    public function storeReseller(Request $request): RedirectResponse
    {
        return $this->store($request, config('billing.bundles.reseller', ['FE', 'Reseller']), 'Reseller access activated.');
    }

    /**
     * @param list<string> $entitlements
     */
    private function store(Request $request, array $entitlements, string $message): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        $bought = $this->purchased($user, $data['email'], $entitlements);

        if ($bought === []) {
            throw ValidationException::withMessages([
                'email' => 'We could not find a purchase for this email. Use the email you paid with; a new purchase can take a few minutes to show.',
            ]);
        }

        // This form is public: it must never touch an account the visitor has not signed in to.
        if ($user && ! $request->user()?->is($user)) {
            throw ValidationException::withMessages([
                'email' => 'Your account is already set up. Log in with the details we emailed you, or use "Forgot your password?".',
            ]);
        }

        $user ??= User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => bcrypt($data['password']),
            'created_by' => 1,
        ]);

        $this->entitlements->grant($user, $bought);
        $this->bootstrap->ensurePersonalOrganization($user);

        if ($request->user()?->is($user)) {
            return redirect()->route('dashboard')->with('success', $message);
        }

        return redirect()->route('login')->with('success', $message);
    }

    /**
     * What recorded, un-refunded JVZoo sales entitle this person to, limited to what the page offers.
     *
     * @param list<string> $offered
     * @return list<string>
     */
    private function purchased(?User $user, string $email, array $offered): array
    {
        $transactions = V2ProductTransaction::query()
            ->when(
                $user,
                fn ($query) => $query->where('user_id', $user->id),
                fn ($query) => $query->where('payload->ccustemail', $email),
            )
            ->get(['product_id', 'transaction_id', 'transaction_type']);

        $refunded = $transactions->where('transaction_type', 'RFND')->pluck('transaction_id');
        $productIds = $transactions->where('transaction_type', 'SALE')
            ->whereNotIn('transaction_id', $refunded)
            ->pluck('product_id');

        $entitlements = V2Product::query()->whereIn('product_id', $productIds)->get()
            ->flatMap(fn (V2Product $product) => $product->entitlements ?? [])
            ->all();

        return array_values(array_intersect($offered, $entitlements));
    }
}
