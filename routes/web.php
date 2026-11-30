<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
| Everything that is not the API, Fortify (/auth), Sanctum or the admin panel is the single-page app: Laravel serves
| its built index.html (frontend/ → public/app) and Vue Router takes over.
*/

Route::get('/{path?}', static function () {
    $index = public_path('app/index.html');

    return is_file($index)
        ? response()->file($index, ['Cache-Control' => 'no-cache'])
        : response('The frontend has not been built yet. Run "npm ci && npm run build" in frontend/.', 503, ['Content-Type' => 'text/plain']);
})->where('path', '^(?!api/|auth/|sanctum/|admin|docs/|app/|up$).*$')->name('spa');
