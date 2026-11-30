<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Sign-up (docs/ONBOARDING_JOURNEY.md step 1): name, work email, password, country, mobile (required in India, where
 * Aadhaar OTP needs it) and acceptance of the current terms. Nothing is sent to CloudBill here.
 */
class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public const string TERMS_VERSION = '2026-11';

    /** @param  array<string, mixed>  $input */
    public function create(array $input): User
    {
        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:strict', 'max:320', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
            'country_code' => ['required', 'string', 'size:2', 'alpha:ascii'],
            'mobile' => ['required_if:country_code,IN', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/D'],
            'terms' => ['accepted'],
        ], ['mobile.regex' => 'Enter the mobile number with its country code, e.g. +919820012345.'])->validate();

        return User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'country_code' => strtoupper($data['country_code']),
            'mobile' => $data['mobile'] ?? null,
            'terms_accepted_at' => now(),
            'terms_version' => self::TERMS_VERSION,
        ]);
    }
}
