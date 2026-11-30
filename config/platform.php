<?php

declare(strict_types=1);

return [
    'admin' => [
        // Authenticator-app MFA for every staff member of the admin panel. Required everywhere except local and tests;
        // never turn it off in production.
        'mfa_required' => (bool) env('ADMIN_MFA_REQUIRED', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],
];
