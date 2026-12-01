<?php

declare(strict_types=1);

return [
    'admin' => [
        // Authenticator-app MFA for every staff member of the admin panel. Required everywhere except local and tests;
        // never turn it off in production.
        'mfa_required' => (bool) env('ADMIN_MFA_REQUIRED', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    // Default limits per organization (staff raise them per organization in the admin panel).
    'compute' => [
        'max_machines' => (int) env('PLATFORM_MAX_MACHINES', 10),
        'max_vcpus' => (int) env('PLATFORM_MAX_VCPUS', 20),
        'max_volume_gb' => (int) env('PLATFORM_MAX_VOLUME_GB', 2000),
        'max_networks' => (int) env('PLATFORM_MAX_NETWORKS', 5),
        // Boot disks are at least this big (and at least the image's own minimum); extra volumes ordered with a machine.
        'min_boot_disk_gb' => (int) env('PLATFORM_MIN_BOOT_DISK_GB', 20),
        'max_volumes_with_machine' => 4,
    ],
];
