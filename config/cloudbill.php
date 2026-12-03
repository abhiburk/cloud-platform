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
    // CloudBill's staff panel, for "Open in CloudBill" links in our admin, and the CloudBill tenant (its slug) we bill in.
    'admin_url' => rtrim((string) env('CLOUDBILL_ADMIN_URL', rtrim((string) env('CLOUDBILL_URL', 'http://cloud-bill.test'), '/').'/admin'), '/'),
    'tenant_slug' => env('CLOUDBILL_TENANT_SLUG') ?: null,
    'timeout_seconds' => (int) env('CLOUDBILL_TIMEOUT', 15),
    // Attempts for safe requests (GET, or a write with an Idempotency-Key) on network errors, 429 and 502–504.
    'attempts' => (int) env('CLOUDBILL_ATTEMPTS', 3),
    // Longest Retry-After we wait inside a request; longer waits fail fast and the caller retries later.
    'max_retry_after_seconds' => 5,

    // Payment models offered at sign-up (a subset of what CloudBill supports). Postpaid is "pay later by invoice".
    'payment_models_offered' => array_values(array_filter(array_map('trim', explode(',', (string) env('CLOUDBILL_PAYMENT_MODELS_OFFERED', 'prepaid,postpaid'))))),

    // Signing secret of our CloudBill webhook endpoint (CloudBill-Signature), and the accepted clock skew.
    'webhook_secret' => env('CLOUDBILL_WEBHOOK_SECRET') ?: null,
    'webhook_tolerance_seconds' => 300,
];
