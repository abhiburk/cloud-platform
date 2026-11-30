<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MeController
{
    /** The signed-in user. */
    public function __invoke(Request $request): JsonResponse
    {
        // Always 200 (a resource answers 201 for a model created in the same request, e.g. right after sign-up).
        return (new UserResource($request->user()))->response()->setStatusCode(200);
    }
}
