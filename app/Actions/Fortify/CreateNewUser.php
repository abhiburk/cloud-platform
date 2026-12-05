<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Modules\Site\Application\Legal;
use Modules\Site\Application\SignUpRules;
use Modules\Site\Domain\LegalDocument;
use Modules\Site\Domain\LegalKind;

/**
 * Sign-up (docs/ONBOARDING_JOURNEY.md step 1): name, work email, password, country, mobile (required in India, where
 * Aadhaar OTP needs it) and, when the operator has published them, acceptance of the terms and privacy policy in force
 * (recorded per version). Nothing is sent to CloudBill here.
 */
class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(private readonly Legal $legal) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): User
    {
        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:strict', 'max:320', Rule::unique(User::class), app(SignUpRules::class)->emailRule()],
            'password' => $this->passwordRules(),
            'country_code' => ['required', 'string', 'size:2', 'alpha:ascii', app(SignUpRules::class)->countryRule()],
            'mobile' => ['required_if:country_code,IN', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/D'],
            'timezone' => ['nullable', 'string', 'timezone:all_with_bc'],   // proposed by the browser (which may name it the old way, e.g. Asia/Calcutta); changeable in the profile
            'terms' => LegalDocument::current(LegalKind::Terms) !== null || LegalDocument::current(LegalKind::Privacy) !== null ? ['accepted'] : ['nullable'],
        ], ['mobile.regex' => 'Enter the mobile number with its country code, e.g. +919820012345.'])->validate();

        // Where the visitor is, when that check is on (Settings → Sign-up and access).
        $visitor = app(SignUpRules::class)->visitorCountry(request());
        if ($visitor !== null && ($refusal = app(SignUpRules::class)->countryRefusal($visitor)) !== null) {
            throw ValidationException::withMessages(['country_code' => $refusal]);
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'country_code' => strtoupper($data['country_code']),
            'mobile' => $data['mobile'] ?? null,
            'timezone' => $data['timezone'] ?? null,
            'terms_accepted_at' => ($input['terms'] ?? false) ? now() : null,
            'terms_version' => LegalDocument::current(LegalKind::Terms)?->version,
        ]);
        $this->legal->acceptAtSignUp($user, request());

        return $user;
    }
}
