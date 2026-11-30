<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The identity details go to the KYC provider only; they are never stored or sent to CloudBill. */
final class VerificationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['required', 'in:pan,aadhaar_otp'],
            'pan' => ['required_if:method,pan', 'nullable', 'string', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/D'],
            'otp' => ['required_if:method,aadhaar_otp', 'nullable', 'string', 'regex:/^\d{6}$/D'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['pan.regex' => 'A PAN is 10 characters: 5 letters, 4 digits, 1 letter (e.g. AABCG1234M).', 'otp.regex' => 'Enter the 6-digit OTP.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('pan'))) {
            $this->merge(['pan' => strtoupper(str_replace(' ', '', $this->string('pan')->toString()))]);
        }
    }
}
