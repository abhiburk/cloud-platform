<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\TokenAbility;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\Requests\ApiTokenRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API tokens for one organization. Everyone sees and revokes their own; owners and admins (who manage members) see and
 * revoke everyone's. A token is shown once, when it is made, and only its owner's role decides what it can be given.
 */
final class ApiTokenController
{
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $tokens = PersonalAccessToken::query()->where('organization_id', $organization->id)->where('tokenable_type', (new User)->getMorphClass())
            ->when(! $member->can(Permission::ManageMembers), fn ($q) => $q->where('tokenable_id', $member->user_id))
            ->latest()->get();
        $names = User::query()->whereIn('id', $tokens->pluck('tokenable_id'))->pluck('name', 'id');

        return new JsonResponse(['data' => array_values($tokens->map(fn (PersonalAccessToken $t): array => self::json($t, $names[$t->tokenable_id] ?? null, $member->user_id))->all())]);
    }

    public function store(ApiTokenRequest $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        /** @var list<string> $abilities */
        $abilities = $request->validated('abilities');
        foreach ($abilities as $ability) {
            if (! $member->role->can(TokenAbility::from($ability)->requires())) {
                throw ValidationException::withMessages(['abilities' => 'Your role can\'t give a token '.str_replace(':', ' ', $ability).' access.']);
            }
        }
        $days = $request->validated('expires_in_days');
        $user = $member->user;
        $new = $user->createToken($request->string('name')->trim()->toString(), $abilities, is_int($days) ? now()->addDays($days) : null);
        /** @var PersonalAccessToken $token */
        $token = $new->accessToken;
        $token->forceFill(['organization_id' => $organization->id])->save();

        // The token itself: in this answer only, never stored in readable form or shown again.
        return new JsonResponse(['data' => [...self::json($token, $user->name, $user->id), 'plain_text_token' => $new->plainTextToken]], 201);
    }

    public function destroy(Request $request, Organization $organization, string $apiToken): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $token = PersonalAccessToken::query()->where('organization_id', $organization->id)->whereKey($apiToken)
            ->when(! $member->can(Permission::ManageMembers), fn ($q) => $q->where('tokenable_id', $member->user_id))->first();
        ($token ?? throw new NotFoundHttpException)->delete();

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private static function json(PersonalAccessToken $t, ?string $owner, string $me): array
    {
        return ['object' => 'api_token', 'id' => $t->id, 'name' => $t->name, 'abilities' => array_values((array) $t->abilities),
            'owner' => ['id' => $t->tokenable_id, 'name' => $owner], 'mine' => $t->tokenable_id === $me,
            'last_used_at' => $t->last_used_at?->toIso8601ZuluString(), 'expires_at' => $t->expires_at?->toIso8601ZuluString(),
            'created_at' => $t->created_at?->toIso8601ZuluString()];
    }
}
