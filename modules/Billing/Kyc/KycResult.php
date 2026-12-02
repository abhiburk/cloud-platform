<?php

declare(strict_types=1);

namespace Modules\Billing\Kyc;

final readonly class KycResult
{
    /**
     * @param  'verified'|'pending'|'rejected'  $status
     * @param  string|null  $subject  who was confirmed, stable across checks (the PAN; for Aadhaar, the provider's stable person reference).
     *                                Kept only as a keyed hash, so a trial credit is given once per person.
     */
    public function __construct(public string $status, public string $reference, public ?string $note = null, public ?string $subject = null) {}
}
