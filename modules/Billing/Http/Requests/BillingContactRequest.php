<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A billing contact: name and email (required when adding), an optional phone, and whether they get billing emails. */
final class BillingContactRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120', 'not_regex:/[\r\n]/'],
            'email' => [$required, 'string', 'email:strict', 'max:320'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'billing_emails' => ['sometimes', 'boolean'],
            // Only "make primary": the primary changes by choosing another one.
            'is_primary' => $this->isMethod('POST') ? ['prohibited'] : ['sometimes', 'accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.regex' => 'Use the international format, e.g. +919820012345.', 'is_primary.accepted' => 'To change the primary contact, make another contact primary.'];
    }
}
