<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Organizations\Domain\Project;

/** A project's name, description, icon and colour (all optional when changing one). */
final class ProjectRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:1', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'purpose' => ['sometimes', 'nullable', 'in:'.implode(',', Project::PURPOSES)],
            'icon' => ['sometimes', 'in:'.implode(',', Project::ICONS)],
            'color' => ['sometimes', 'in:'.implode(',', Project::COLORS)],
        ];
    }

    /** @return array{name?: string, description?: string|null, purpose?: string|null, icon?: string, color?: string} */
    public function project(): array
    {
        /** @var array{name?: string, description?: string|null, purpose?: string|null, icon?: string, color?: string} $data */
        $data = $this->validated();
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }
}
