<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A CloudBill webhook event, kept once per event id (deliveries can repeat).
 *
 * @property string $id
 * @property string $type
 * @property array<string, mixed> $payload
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 */
class CloudBillEvent extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'cloudbill_events';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'array', 'received_at' => 'immutable_datetime', 'processed_at' => 'immutable_datetime'];
    }
}
