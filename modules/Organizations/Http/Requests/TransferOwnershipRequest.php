<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class TransferOwnershipRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member_id' => ['required', 'uuid']];
    }
}
