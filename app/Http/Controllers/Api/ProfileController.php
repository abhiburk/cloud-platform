<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\DeleteAccountRequest;
use App\Http\Requests\ProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Device;
use App\Support\SquareImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Organizations\Application\AccountDeletion;

/**
 * Your own profile (docs/CUSTOMER_PLAN.md §3): time zone, country and mobile, profile photo, where you are signed in,
 * and your passkeys. Name, email, password and two-step sign-in are Fortify's routes under /auth.
 */
final class ProfileController
{
    public function update(ProfileRequest $request): JsonResponse
    {
        $user = self::user($request);
        $data = $request->validated();
        if (isset($data['country_code'])) {
            $data['country_code'] = strtoupper((string) $data['country_code']);
        }
        if (isset($data['preferences'])) {
            $data['preferences'] = [...($user->preferences ?? []), ...array_map('boolval', (array) $data['preferences'])];
        }
        $user->forceFill($data)->save();

        return (new UserResource($user))->response()->setStatusCode(200);
    }

    /** A profile photo: JPEG, PNG or WebP up to 2 MB, kept as a 256 × 256 WebP square. */
    public function storeAvatar(Request $request): JsonResponse
    {
        $request->validate(['photo' => SquareImage::rules()]);
        $user = self::user($request);
        $path = SquareImage::store($request->file('photo'), 'avatars', 'photo');
        if ($user->avatar_path !== null) {
            Storage::disk('public')->delete($user->avatar_path);
        }
        $user->forceFill(['avatar_path' => $path])->save();

        return (new UserResource($user))->response()->setStatusCode(200);
    }

    public function destroyAvatar(Request $request): JsonResponse
    {
        $user = self::user($request);
        if ($user->avatar_path !== null) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return (new UserResource($user))->response()->setStatusCode(200);
    }

    /** Where you are signed in: this browser first, then the most recently active. */
    public function sessions(Request $request): JsonResponse
    {
        $current = $request->hasSession() ? $request->session()->getId() : null;   // none for API tokens
        $rows = DB::table('sessions')->where('user_id', self::user($request)->id)->orderByDesc('last_activity')->limit(50)->get();

        return new JsonResponse(['data' => $rows->map(static fn (object $s): array => [
            'id' => hash('sha256', (string) $s->id),   // never the session id itself
            'current' => $s->id === $current, 'ip' => $s->ip_address, 'device' => Device::label((string) $s->user_agent),
            'last_active_at' => date(DATE_ATOM, (int) $s->last_activity),
        ])->sortByDesc('current')->values()->all()]);
    }

    /** Signs out one other device (`id` from the list), or every other one (`id` = others). */
    public function destroySession(Request $request, string $session): JsonResponse
    {
        $user = self::user($request);
        $current = $request->hasSession() ? $request->session()->getId() : '';
        $rows = DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $current)->pluck('id');
        $ids = $session === 'others' ? $rows->all() : $rows->filter(static fn (string $id): bool => hash_equals(hash('sha256', $id), $session))->all();
        if ($ids === [] && $session !== 'others') {
            abort(404);
        }
        DB::table('sessions')->whereIn('id', $ids)->delete();
        if ($session === 'others') {
            // "Remember me" cookies elsewhere stop working too.
            $user->forceFill(['remember_token' => Str::random(60)])->save();
        }

        return new JsonResponse(null, 204);
    }

    /** Your passkeys (adding and removing them are Fortify's routes, behind a password confirmation). */
    public function passkeys(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => self::user($request)->passkeys()->orderBy('created_at')->get()->map(static fn ($p): array => [
            'id' => $p->id, 'name' => $p->name, 'created_at' => $p->created_at?->toIso8601ZuluString(), 'last_used_at' => $p->last_used_at?->toIso8601ZuluString(),
        ])->all()]);
    }

    /** Who would block deleting the account (organizations the person owns), before they type their password. */
    public function deletion(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => ['owned_organizations' => app(AccountDeletion::class)->blockers(self::user($request))]]);
    }

    /** Deletes the signed-in person's account and signs them out. */
    public function destroy(DeleteAccountRequest $request): JsonResponse
    {
        app(AccountDeletion::class)->delete(self::user($request));
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return new JsonResponse(null, 204);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
