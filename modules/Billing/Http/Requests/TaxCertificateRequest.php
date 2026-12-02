<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The certificate for withheld tax (Form 16A): its number and the date it was issued. */
final class TaxCertificateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'certificate_number' => ['required', 'string', 'max:64', 'not_regex:/[\x00-\x1F\x7F]/'],
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
