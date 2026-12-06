<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\ObjectStorage\Domain\Bucket;

/** A new bucket (docs/OBJECT_STORAGE.md). */
final class BucketRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** 3–63 lowercase letters, digits and hyphens; unique in the object store. */
            'name' => ['required', 'string', 'min:3', 'max:63', 'regex:'.Bucket::NAME_RULE],
            'region_id' => ['required', 'uuid'],
            /** Most it may hold, in GB (CloudStack needs one). */
            'quota_gb' => ['required', 'integer', 'between:1,100000'],
            /** private, or public: anyone can read its objects. */
            'policy' => ['sometimes', 'in:private,public'],
            'versioning' => ['sometimes', 'boolean'],
            'project_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, digits and hyphens, starting and ending with a letter or digit.'];
    }
}
