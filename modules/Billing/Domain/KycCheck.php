<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One identity check: which provider and method, its result and the provider's reference. Never the PAN, Aadhaar or
 * any other identity number.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $provider
 * @property string $method
 * @property string $status
 * @property string|null $provider_reference
 * @property string|null $note
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $identity_hash keyed hash of who was verified (never the number): the trial credit's "once per person"
 * @property CarbonImmutable $created_at
 */
class KycCheck extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reviewed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
