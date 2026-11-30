<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Organizations\Domain\Role;

final class InvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:strict', 'max:320'],
            'role' => ['required', Rule::enum(Role::class)->only(Role::assignable())],
        ];
    }
}
