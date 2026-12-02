<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** When to warn about a low wallet: an amount in the account's currency, or null for the default. */
final class LowBalanceAlertRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['amount' => ['present', 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['amount.regex' => 'Enter an amount like 1500 or 1500.50.'];
    }
}
