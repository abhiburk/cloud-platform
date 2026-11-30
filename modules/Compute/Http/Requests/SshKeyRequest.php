<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SshKeyRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:60'], 'public_key' => ['required', 'string', 'max:16000']];
    }
}
