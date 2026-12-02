<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** TDS deducted on an invoice: the amount (in the invoice's currency), the section, the date and an optional note. */
final class TaxWithholdingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/', 'not_in:0,0.0,0.00'],
            'section' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9()\-]+$/'],
            'deducted_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
