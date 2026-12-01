<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\ProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        $user->forceFill($data)->save();

        return (new UserResource($user))->response()->setStatusCode(200);
    }

    /** A profile photo: JPEG, PNG or WebP up to 2 MB, cropped to a square and kept at 256 × 256 (WebP). */
    public function storeAvatar(Request $request): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64,max_width=6000,max_height=6000']]);
        $user = self::user($request);
        $source = @imagecreatefromstring((string) file_get_contents($request->file('photo')->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages(['photo' => 'This image could not be read. Try a JPEG or PNG.']);
        }
        // Centre square, scaled to 256 px; re-encoding also drops anything hidden in the upload (EXIF, scripts).
        $side = min(imagesx($source), imagesy($source));
        $square = imagecreatetruecolor(256, 256);
        imagecopyresampled($square, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), 256, 256, $side, $side);
        ob_start();
        imagewebp($square, null, 85);
        $bytes = (string) ob_get_clean();
        $path = 'avatars/'.$user->id.'-'.Str::lower(Str::random(10)).'.webp';
        Storage::disk('public')->put($path, $bytes, 'public');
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
            'current' => $s->id === $current, 'ip' => $s->ip_address, 'device' => self::device((string) $s->user_agent),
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

    /** "Chrome on macOS" from a user agent: browser and system only. */
    private static function device(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge', str_contains($agent, 'OPR/') => 'Opera', str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome', str_contains($agent, 'Safari/') => 'Safari', default => 'A browser',
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS', str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Mac OS X') => 'macOS', str_contains($agent, 'Windows') => 'Windows', str_contains($agent, 'Linux') => 'Linux', default => null,
        };

        return $system === null ? $browser : "{$browser} on {$system}";
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
