<?php

declare(strict_types=1);

namespace Modules\Billing\Kyc;

final readonly class KycResult
{
    /** @param  'verified'|'pending'|'rejected'  $status */
    public function __construct(public string $status, public string $reference, public ?string $note = null) {}
}
