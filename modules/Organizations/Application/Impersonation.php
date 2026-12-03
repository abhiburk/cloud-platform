<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\StaffImpersonation;

/**
 * Staff signing into the portal as one of an organization's members, to see what they see (support). The session is
 * marked, so the portal shows a banner and refuses what only the person may do (Http\Middleware\BlockWhileImpersonating);
 * each one is recorded with its reason.
 */
final class Impersonation
{
    public const string SESSION_KEY = 'impersonation';

    public function start(Request $request, Staff $staff, Organization $organization, string $userId, string $reason): void
    {
        $member = Member::query()->where('organization_id', $organization->id)->where('user_id', $userId)->firstOrFail();
        $user = User::query()->findOrFail($member->user_id);
        $this->end($request);
        $record = StaffImpersonation::query()->create(['staff_id' => $staff->id, 'user_id' => $user->id, 'organization_id' => $organization->id,
            'reason' => mb_substr(trim($reason), 0, 500), 'started_at' => now()]);
        Auth::guard('web')->login($user);
        // Show this organization; the person's own choice comes back when the session ends.
        $previous = $user->current_organization_id;
        $user->forceFill(['current_organization_id' => $organization->id])->save();
        session()->put(self::SESSION_KEY, ['id' => $record->id, 'staff' => $staff->name, 'organization_id' => $organization->id, 'previous_organization_id' => $previous]);
        Log::info('Staff signed in as a customer', ['staff_id' => $staff->id, 'user_id' => $user->id, 'organization_id' => $organization->id, 'impersonation_id' => $record->id]);
    }

    /** @return array{id: string, staff: string, organization_id: string}|null */
    public function current(Request $request): ?array
    {
        $value = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        return is_array($value) && is_string($value['id'] ?? null) ? ['id' => $value['id'], 'staff' => (string) ($value['staff'] ?? ''), 'organization_id' => (string) ($value['organization_id'] ?? '')] : null;
    }

    /** Ends it (signs the customer out of this browser), returning the organization it was for. */
    public function end(Request $request): ?string
    {
        $current = $this->current($request);
        if ($current === null) {
            return null;
        }
        StaffImpersonation::query()->whereKey($current['id'])->whereNull('ended_at')->update(['ended_at' => now()]);
        $previous = session()->get(self::SESSION_KEY.'.previous_organization_id');
        $user = Auth::guard('web')->user();
        if ($user instanceof User && is_string($previous) && $previous !== $user->current_organization_id) {
            $user->forceFill(['current_organization_id' => $previous])->save();
        }
        session()->forget(self::SESSION_KEY);
        Auth::guard('web')->logout();

        return $current['organization_id'];
    }
}
