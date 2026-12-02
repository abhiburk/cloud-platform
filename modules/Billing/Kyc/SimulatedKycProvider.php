<?php

declare(strict_types=1);

namespace Modules\Billing\Kyc;

use Illuminate\Support\Str;

/**
 * A stand-in identity provider for development, with predictable outcomes:
 * PAN ending in X → rejected (name mismatch), ending in P → pending (manual review), anything else → verified.
 * Aadhaar OTP 000000 → rejected, 111111 → pending, any other 6 digits → verified.
 */
final class SimulatedKycProvider implements KycProvider
{
    public function name(): string
    {
        return 'simulated';
    }

    public function verify(string $method, array $details, string $legalName): KycResult
    {
        $reference = 'sim_'.Str::lower(Str::random(16));
        if ($method === 'pan') {
            $pan = $details['pan'] ?? '';

            return match (substr($pan, -1)) {
                'X' => new KycResult('rejected', $reference, "The name on the PAN does not match \"{$legalName}\"."),
                'P' => new KycResult('pending', $reference, null, $pan),
                default => new KycResult('verified', $reference, null, $pan),
            };
        }

        // Simulated: the person is their name (a real eKYC provider returns a stable reference for the Aadhaar holder).
        $person = 'aadhaar:'.mb_strtolower(trim($legalName));

        return match ($details['otp'] ?? '') {
            '000000' => new KycResult('rejected', $reference, 'The Aadhaar details could not be confirmed with this OTP.'),
            '111111' => new KycResult('pending', $reference, null, $person),
            default => new KycResult('verified', $reference, null, $person),
        };
    }
}
