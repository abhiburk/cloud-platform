<?php

declare(strict_types=1);

/*
| The CloudBill billing engine this platform uses, through its REST API only (contract v1.1,
| ~/Herd/cloud-bill/docs/INTEGRATION_CONTRACT_V1.md). The key is an integration API key (cbk_live_… / cbk_test_…),
| kept in .env, never in code.
*/

return [
    'url' => rtrim((string) env('CLOUDBILL_URL', 'http://cloud-bill.test'), '/'),
    'key' => env('CLOUDBILL_API_KEY') ?: null,
    'timeout_seconds' => (int) env('CLOUDBILL_TIMEOUT', 15),
    // Attempts for safe requests (GET, or a write with an Idempotency-Key) on network errors, 429 and 502–504.
    'attempts' => (int) env('CLOUDBILL_ATTEMPTS', 3),
    // Longest Retry-After we wait inside a request; longer waits fail fast and the caller retries later.
    'max_retry_after_seconds' => 5,
];
