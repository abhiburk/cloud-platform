<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\OrganizationClosureController;

/*
| Everything that is not the API, Fortify (/auth), Sanctum or the admin panel is the single-page app: Laravel serves
| its built index.html (frontend/ → public/app) and Vue Router takes over.
*/

// The link in the owner's "closing" email: cancels closing, then opens the portal (signed, valid until the closing date).
Route::get('/organizations/{organization}/closure/cancel', [OrganizationClosureController::class, 'cancelFromEmail'])->whereUuid('organization')
    ->middleware(['signed:relative', 'throttle:10,1'])->name('closure.cancel-from-email');

Route::get('/{path?}', static function () {
    $index = public_path('app/index.html');

    return is_file($index)
        ? response()->file($index, ['Cache-Control' => 'no-cache'])
        : response('The frontend has not been built yet. Run "npm ci && npm run build" in frontend/.', 503, ['Content-Type' => 'text/plain']);
})->where('path', '^(?!api/|auth/|sanctum/|admin|docs/|app/|up$).*$')->name('spa');
