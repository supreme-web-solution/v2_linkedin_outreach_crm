<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\V2\Services\EntitlementService;
use App\V2\Services\UserBootstrapService;
use App\V2\WhiteLabel\BrandContext;
use App\V2\WhiteLabel\BrandResolver;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $brand = app(BrandContext::class)->current();

        if ($brand && ! app(BrandResolver::class)->hasPendingInvite($brand, (string) $input['email'])) {
            throw ValidationException::withMessages(['email' => 'You need an invitation to create an account here.']);
        }

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        // Always create a personal workspace so the web CRM and extension share an org.
        app(UserBootstrapService::class)->ensurePersonalOrganization($user);

        if (! config('billing.require_entitlement', true)) {
            app(EntitlementService::class)->grant($user, config('billing.bundles.fe', ['FE']));
        }

        return $user;
    }
}
