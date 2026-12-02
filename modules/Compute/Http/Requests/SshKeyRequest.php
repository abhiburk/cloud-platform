<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SshKeyRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        // `project_id`: only that project's machines can use it; none: every project's.
        return ['name' => ['required', 'string', 'max:60'], 'public_key' => ['required', 'string', 'max:16000'], 'project_id' => ['nullable', 'uuid']];
    }
}
