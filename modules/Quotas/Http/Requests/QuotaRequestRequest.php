<?php

declare(strict_types=1);

namespace Modules\Quotas\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;

/** Asking for a higher limit: which resource (and region), how much, and why. */
final class QuotaRequestRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'resource' => ['required', 'string', Rule::in(array_map(fn (QuotaResource $r): string => $r->key, app(QuotaRegistry::class)->all()))],
            'region_id' => ['nullable', 'uuid', Rule::exists('catalog_regions', 'id')],
            'requested_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
