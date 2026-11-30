<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class FundingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'api.v1.billing.top-up-link' => ['amount' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/D']],
            'api.v1.billing.payment-method-link' => ['type' => ['required', 'in:card,upi_autopay']],
            default => ['payment_model' => ['required', 'in:prepaid,postpaid']],
        };
    }
}
