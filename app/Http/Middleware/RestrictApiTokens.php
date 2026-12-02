<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API tokens reach only their organization's API (and GET /me): never another organization, the person's own settings,
 * the team or the tokens themselves. Requests signed in through the portal are not affected.
 */
final class RestrictApiTokens
{
    public function handle(Request $request, Closure $next): Response
    {
        // Resolved through Sanctum's guard here, as this runs before a route's own `auth:sanctum`.
        $token = $request->bearerToken() === null ? null : $request->user('sanctum')?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return $next($request);
        }
        $organization = (string) $token->organization_id;
        $path = $request->path();
        $allowed = ($path === 'api/v1/me' && $request->isMethod('GET'))
            || ($organization !== '' && str_starts_with($path, "api/v1/organizations/{$organization}/")
                && preg_match('#/(api-tokens|members|invitations|notification-preferences|current-project|closure)(/|$)#', $path) !== 1);

        return $allowed ? $next($request) : response()->json(['message' => 'API tokens only reach the resources and billing of the organization they were made for.', 'code' => 'token_not_allowed'], 403);
    }
}
