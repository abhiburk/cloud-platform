<?php

declare(strict_types=1);

namespace Modules\Billing\CloudBill;

use RuntimeException;

/**
 * A CloudBill call that failed: an error answer (with CloudBill's stable `code` and field errors) or no answer at all
 * (`status` 0: network error, timeout, or no API key configured).
 */
final class CloudBillException extends RuntimeException
{
    /** @param  array<string, list<string>>  $fieldErrors  field (CloudBill's dotted path) → messages */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fieldErrors = [],
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }

    public function isValidation(): bool
    {
        return $this->status === 422;
    }

    /** Worth trying again later: no answer, rate limited, or CloudBill temporarily unavailable. */
    public function isTransient(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
