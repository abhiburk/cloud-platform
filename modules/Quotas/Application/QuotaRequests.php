<?php

declare(strict_types=1);

namespace Modules\Quotas\Application;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Quotas\Domain\QuotaRequest;

/**
 * Customers ask for a higher limit with a reason; staff approve it (it becomes the organization's override, possibly
 * at a different number) or decline it with a note. The organization's admins are told either way.
 */
final readonly class QuotaRequests
{
    public function __construct(private Quotas $quotas, private QuotaRegistry $registry, private Notifier $notifier) {}

    public function request(Organization $organization, User $user, string $resource, ?string $regionId, int $limit, string $reason): QuotaRequest
    {
        $current = $regionId === null ? $this->quotas->limit($organization->id, $resource) : ($this->quotas->limits($organization->id)[$resource][$regionId]['limit'] ?? null);
        if ($current !== null && $limit <= $current) {
            throw ValidationException::withMessages(['requested_limit' => "Ask for more than today's {$current}."]);
        }
        $waiting = ValidationException::withMessages(['resource' => 'There is already a request for this waiting for us. Withdraw it to ask again.']);
        if (QuotaRequest::query()->where('organization_id', $organization->id)->where('resource', $resource)->where('status', 'pending')
            ->when($regionId === null, fn ($q) => $q->whereNull('region_id'), fn ($q) => $q->where('region_id', $regionId))->exists()) {
            throw $waiting;
        }
        try {
            // In its own savepoint: two at once meet the unique index, and the loser must not spoil an outer transaction.
            return DB::transaction(fn (): QuotaRequest => QuotaRequest::query()->create(['organization_id' => $organization->id, 'requested_by' => $user->id, 'resource' => $resource,
                'region_id' => $regionId, 'current_limit' => $current, 'requested_limit' => $limit, 'reason' => $reason, 'status' => 'pending']));
        } catch (UniqueConstraintViolationException) {
            throw $waiting;
        }
    }

    public function withdraw(QuotaRequest $request): void
    {
        QuotaRequest::query()->whereKey($request->id)->where('status', 'pending')->update(['status' => 'withdrawn', 'updated_at' => now()]);
    }

    /** Staff: grants `$limit` (by default what was asked) as the organization's own limit. */
    public function approve(QuotaRequest $request, string $staffName, ?int $limit = null, ?string $note = null): void
    {
        $granted = $limit ?? $request->requested_limit;
        $decided = DB::transaction(function () use ($request, $staffName, $granted, $note): bool {
            if (QuotaRequest::query()->whereKey($request->id)->where('status', 'pending')->update(['status' => 'approved', 'decision_note' => $note, 'decided_by' => $staffName,
                'decided_at' => now(), 'updated_at' => now()]) !== 1) {
                return false;
            }
            $this->quotas->setOverride($request->organization_id, $request->resource, $request->region_id, $granted, "Request approved by {$staffName}");

            return true;
        });
        if ($decided) {
            $label = $this->registry->get($request->resource)->noun;
            $this->tell($request, 'Your limit was raised', "You can now have up to {$granted} {$label}.".($note ? " {$note}" : ''), 'success');
        }
    }

    public function decline(QuotaRequest $request, string $staffName, string $note): void
    {
        if (QuotaRequest::query()->whereKey($request->id)->where('status', 'pending')->update(['status' => 'declined', 'decision_note' => $note, 'decided_by' => $staffName,
            'decided_at' => now(), 'updated_at' => now()]) === 1) {
            $label = $this->registry->get($request->resource)->noun;
            $this->tell($request, 'Your request for more '.$label.' was declined', $note, 'warning');
        }
    }

    /** @param  'success'|'warning'  $level */
    private function tell(QuotaRequest $request, string $title, string $body, string $level): void
    {
        $organization = Organization::query()->find($request->organization_id);
        if ($organization !== null) {
            $this->notifier->toMembers($organization, new PortalMessage(Category::Resources, $title, $body, '/organization/limits', $level, $organization->id, template: 'quota.request_answered'), Permission::UpdateOrganization);
        }
    }
}
