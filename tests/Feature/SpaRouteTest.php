<?php

declare(strict_types=1);

/* The single-page app's catch-all route: app paths get the app, missing build files get a real 404. */

it('answers a missing build file with 404, not the app page', function (): void {
    $this->get('/app/assets/Dashboard-old0hash.js')->assertNotFound();
});

it('serves the app (or says it is not built) for app paths', function (): void {
    $status = $this->get('/team')->getStatusCode();

    expect($status)->toBeIn([200, 503]);
});
