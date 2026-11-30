<?php

declare(strict_types=1);

namespace Modules\Billing\Kyc;

/** An identity-verification provider. It sees the identity details; the platform keeps only the result. */
interface KycProvider
{
    public function name(): string;

    /**
     * @param  'pan'|'aadhaar_otp'  $method
     * @param  array<string, string>  $details  e.g. ['pan' => …] or ['otp' => …]; never stored
     */
    public function verify(string $method, array $details, string $legalName): KycResult;
}
