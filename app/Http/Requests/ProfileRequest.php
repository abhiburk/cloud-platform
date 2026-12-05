<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Site\Application\Languages;

/** Your profile beyond name and email (Fortify's): time zone (empty: the browser's), country and mobile. */
final class ProfileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'nullable', 'string', 'timezone:all_with_bc'],
            /** The language of their emails: one Settings → Languages offers. */
            'locale' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(app(Languages::class)->offered()))],   // browsers list some zones by their old names (Asia/Calcutta)
            'country_code' => ['sometimes', 'string', 'size:2', 'alpha:ascii'],
            'mobile' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/D', 'required_if:country_code,IN'],
            // Known preferences only (merged into what is saved).
            'preferences' => ['sometimes', 'array:hide_getting_started,product_news'],
            'preferences.hide_getting_started' => ['sometimes', 'boolean'],
            'preferences.product_news' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['mobile.regex' => 'Enter the mobile number with its country code, e.g. +919820012345.', 'timezone.timezone' => 'Choose a time zone from the list.'];
    }
}
