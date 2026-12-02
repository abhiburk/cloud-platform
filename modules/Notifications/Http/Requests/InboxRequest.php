<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Which inbox: an organization's entries (with the person's own, e.g. security), or only the person's own. */
final class InboxRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'organization_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'string', 'in:all,unread'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
