<?php

declare(strict_types=1);

return [
    // Which cloud runs the machines: `simulated` (a stand-in CloudStack) until the real CloudStack adapter exists.
    'provider' => env('INFRASTRUCTURE_PROVIDER', 'simulated'),

    'simulated' => [
        // How long each simulated job (deploy, start, stop, destroy) takes before it finishes.
        'job_seconds' => (int) env('SIMULATED_CLOUDSTACK_JOB_SECONDS', 8),
    ],
];
