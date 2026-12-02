<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Per organization: email and inbox on or off for resources, billing alerts and team. */
final class NotificationPreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = ['preferences' => ['required', 'array:resources,billing,team']];
        foreach (['resources', 'billing', 'team'] as $category) {
            $rules["preferences.{$category}"] = ['sometimes', 'array:email,portal'];
            $rules["preferences.{$category}.email"] = ['sometimes', 'boolean'];
            $rules["preferences.{$category}.portal"] = ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
