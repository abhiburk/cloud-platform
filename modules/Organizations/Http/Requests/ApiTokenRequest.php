<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Organizations\Domain\TokenAbility;

/** A new API token: a name, what it may do (at least one ability), and how long it lasts (null: until revoked). */
final class ApiTokenRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80', 'not_regex:/[\r\n]/'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', 'distinct', Rule::enum(TokenAbility::class)],
            'expires_in_days' => ['present', 'nullable', 'integer', 'in:7,30,90,365'],
        ];
    }
}
