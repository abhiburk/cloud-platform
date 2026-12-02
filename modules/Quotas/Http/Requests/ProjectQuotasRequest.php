<?php

declare(strict_types=1);

namespace Modules\Quotas\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;

/**
 * A project's own caps, as a list (resource keys contain dots): each resource with a number, or null for none.
 * Resources left out stay as they are.
 */
final class ProjectQuotasRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'limits' => ['required', 'array', 'max:100'],
            'limits.*.resource' => ['required', 'string', 'distinct', Rule::in(array_map(fn (QuotaResource $r): string => $r->key, app(QuotaRegistry::class)->all()))],
            'limits.*.limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
    }

    /** @return array<string, int|null> */
    public function limits(): array
    {
        $limits = [];
        foreach ((array) $this->validated('limits') as $row) {
            $limits[(string) $row['resource']] = $row['limit'] === null ? null : (int) $row['limit'];
        }

        return $limits;
    }
}
