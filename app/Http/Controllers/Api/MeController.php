<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Organizations\Application\Impersonation;

final class MeController
{
    /** The signed-in user. */
    public function __invoke(Request $request): JsonResponse
    {
        // Always 200 (a resource answers 201 for a model created in the same request, e.g. right after sign-up).
        return (new UserResource($request->user()))->response()->setStatusCode(200);
    }

    /** Ends a staff member's session as this customer; the browser goes back to the organization in the admin. */
    public function endImpersonation(Request $request, Impersonation $impersonation): JsonResponse
    {
        $organization = $impersonation->end($request);

        return new JsonResponse(['data' => ['redirect' => $organization === null ? url('/admin') : OrganizationResource::getUrl('view', ['record' => $organization])]]);
    }
}
