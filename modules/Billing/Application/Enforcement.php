<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Contracts\MachinePower;
use Modules\Billing\Contracts\ResourceTeardown;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\EnforcementDirective;
use Throwable;

/**
 * Carries out CloudBill's enforcement requests for an organization's billing account (CloudBill ENFORCEMENT.md §5–6)
 * and reports each one back: accepted, then completed, failed or rejected.
 *
 * - restrict / lift_restriction: nothing new may be created or started (the `billing.ready` gate) / again allowed.
 * - suspend: as restricted, and every machine is stopped; it completes once none runs. Disks, addresses and data stay.
 * - resume: the machines the suspension stopped are started again.
 * - terminate (only ever sent after a staff approval in CloudBill): stopped like a suspension, then it waits for staff.
 *   The portal never deletes anything on its own: staff either delete everything (`tearDown`, completed once nothing is
 *   left) or keep the organization (`keep`, reported rejected). A termination CloudBill cancels meanwhile is let go too.
 *
 * Requests come by webhook and, as a catch-up, from CloudBill's list every minute (`sync`). Each is acted on once: a
 * request is claimed by a conditional update, so a webhook and the catch-up never both act. A request CloudBill
 * retries after a reported failure is acted on again.
 */
final readonly class Enforcement
{
    private const array ACTIONS = ['restrict', 'lift_restriction', 'suspend', 'resume', 'terminate'];

    /** How long stopping or starting machines may take before the request is reported as failed (CloudBill retries). */
    private const int SETTLE_HOURS = 2;

    public function __construct(private CloudBillClient $cloudBill, private MachinePower $power, private ResourceTeardown $teardown, private BillingAlerts $alerts) {}

    /** @param  array<string, mixed>  $directive  CloudBill's enforcement_action */
    public function receive(array $directive): void
    {
        $id = $directive['id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || ! in_array($directive['status'] ?? null, ['requested', 'accepted', 'in_progress'], true)) {
            return;     // cancelled, superseded or already finished in CloudBill
        }
        $account = is_array($directive['billing_account'] ?? null) ? ($directive['billing_account']['id'] ?? null) : null;
        $profile = is_string($account) ? BillingProfile::query()->where('cloudbill_billing_account_id', $account)->first() : null;
        EnforcementDirective::query()->insertOrIgnore(['id' => $id, 'organization_id' => $profile?->organization_id, 'action' => (string) ($directive['action'] ?? ''),
            'reason' => is_string($directive['reason_code'] ?? null) ? Str::limit($directive['reason_code'], 60, '') : null,
            'status' => 'received', 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        if (EnforcementDirective::query()->whereKey($id)->whereIn('status', ['received', 'failed'])->update(['status' => 'acting', 'updated_at' => now()]) === 1) {
            $this->act(EnforcementDirective::query()->findOrFail($id), $profile, (string) ($directive['scope'] ?? ''), $directive);
        }
    }

    /** Every minute: requests a webhook missed, requests left half done, and stops or starts still under way. */
    public function sync(): void
    {
        $cursor = null;
        do {
            $page = $this->cloudBill->get('enforcement-actions', array_filter(['limit' => 100, 'cursor' => $cursor]));
            foreach (is_array($page['data'] ?? null) ? $page['data'] : [] as $directive) {
                if (is_array($directive)) {
                    $this->receive($directive);
                }
            }
            $cursor = ($page['meta']['has_more'] ?? false) === true && is_string($page['meta']['next_cursor'] ?? null) ? $page['meta']['next_cursor'] : null;
        } while ($cursor !== null);

        // Claimed but never finished (the process died): reported as failed, so CloudBill retries it.
        foreach (EnforcementDirective::query()->where('status', 'acting')->where('updated_at', '<', now()->subMinutes(15))->get() as $row) {
            $this->report($row, 'failed', 'The portal stopped while carrying this out.');
        }
        // A termination waiting for staff that CloudBill cancelled or superseded meanwhile: let go.
        foreach (EnforcementDirective::query()->where('status', 'awaiting_staff')->get() as $row) {
            try {
                $status = $this->cloudBill->get("enforcement-actions/{$row->id}")['data']['status'] ?? null;
                if (in_array($status, ['cancelled', 'superseded'], true)) {
                    $row->forceFill(['status' => 'cancelled', 'message' => "CloudBill {$status} it."])->save();
                    $this->release($row);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        foreach (EnforcementDirective::query()->whereIn('status', ['in_progress', 'deleting'])->get() as $row) {
            try {
                $this->settle($row);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** Staff: carry out a termination waiting for them. Deletes every resource; completed once nothing is left. */
    public function tearDown(EnforcementDirective $row, string $staffName): void
    {
        if (EnforcementDirective::query()->whereKey($row->id)->where('status', 'awaiting_staff')->update(['status' => 'deleting', 'updated_at' => now()]) !== 1) {
            return;
        }
        $row->refresh()->forceFill(['message' => "{$staffName} started deleting everything."])->save();
        $this->acknowledge($row, 'in_progress', "Staff ({$staffName}) are deleting every resource.");
        $this->settle($row);
    }

    /** Staff: decline a termination waiting for them. Reported rejected; what it imposed is lifted. */
    public function keep(EnforcementDirective $row, string $staffName, string $note): void
    {
        if (EnforcementDirective::query()->whereKey($row->id)->where('status', 'awaiting_staff')->update(['status' => 'acting', 'updated_at' => now()]) !== 1) {
            return;
        }
        $this->report($row->refresh(), 'rejected', Str::limit("Staff ({$staffName}) kept the organization: {$note}", 1000, ''));
        $this->release($row);
    }

    /**
     * A termination let go: no longer being closed, and no longer suspended unless a suspension of CloudBill's own is in
     * effect (the latest of its suspend and resume carried out is a suspend); then the stopped machines start again.
     */
    private function release(EnforcementDirective $row): void
    {
        $profile = BillingProfile::query()->where('organization_id', $row->organization_id)->first();
        if ($profile === null) {
            return;
        }
        $suspended = EnforcementDirective::query()->where('organization_id', $row->organization_id)->whereIn('action', ['suspend', 'resume'])
            ->where('status', 'completed')->latest('completed_at')->value('action') === 'suspend';
        $profile->forceFill(['terminate_requested_at' => null, 'suspended_at' => $suspended ? $profile->suspended_at : null]);
        if ($profile->restricted_at === null && $profile->suspended_at === null) {
            $profile->enforcement_reason = null;
        }
        $profile->save();
        AccountStatus::forget((string) $profile->cloudbill_billing_account_id);
        if (! $suspended) {
            $this->power->restartStopped((string) $row->organization_id);
        }
    }

    /** @param  array<string, mixed>  $directive  CloudBill's enforcement_action, for the members' notice */
    private function act(EnforcementDirective $row, ?BillingProfile $profile, string $scope, array $directive): void
    {
        if ($profile === null || $scope !== 'billing_account' || ! in_array($row->action, self::ACTIONS, true)) {
            $this->report($row, 'rejected', $profile === null ? 'No organization in the portal has this billing account.'
                : "The portal carries out restrict, suspend, resume and terminate for a whole billing account, not {$row->action} for {$scope}.");

            return;
        }
        try {
            $this->acknowledge($row, 'accepted', null);
            $profile->forceFill(match ($row->action) {
                'restrict' => ['restricted_at' => now(), 'enforcement_reason' => $row->reason],
                'lift_restriction' => ['restricted_at' => null],
                'suspend' => ['suspended_at' => now(), 'enforcement_reason' => $row->reason],
                'resume' => ['suspended_at' => null],
                default => ['suspended_at' => $profile->suspended_at ?? now(), 'terminate_requested_at' => now(), 'enforcement_reason' => $row->reason],
            });
            if ($profile->restricted_at === null && $profile->suspended_at === null) {
                $profile->enforcement_reason = null;
            }
            $profile->save();
            AccountStatus::forget((string) $profile->cloudbill_billing_account_id);
            $row->forceFill(['acted_at' => now()])->save();
            // Told when carried out (by webhook or the catch-up alike), once: never from a late or repeated webhook.
            $this->alerts->handle('enforcement.action_requested', $directive);
            $this->settle($row);
        } catch (Throwable $exception) {
            report($exception);
            $this->report($row, 'failed', 'The portal could not carry this out: '.Str::limit($exception->getMessage(), 300));
        }
    }

    /** Completes the request once the machines are where it wants them; until then it is in progress. */
    private function settle(EnforcementDirective $row): void
    {
        $organization = (string) $row->organization_id;
        if ($row->status === 'deleting') {     // staff are carrying out a termination: no time limit, they watch it
            if ($this->teardown->tearDown($organization)) {
                $this->report($row, 'completed', 'Every resource is deleted.');
            }

            return;
        }
        $done = match ($row->action) {
            'suspend', 'terminate' => $this->power->stopAll($organization),
            'resume' => $this->power->restartStopped($organization),
            default => true,
        };
        if (! $done) {
            if ($row->status !== 'in_progress') {
                $this->acknowledge($row, 'in_progress', null);
                $row->forceFill(['status' => 'in_progress'])->save();
            } elseif ($row->acted_at !== null && $row->acted_at->lt(now()->subHours(self::SETTLE_HOURS))) {
                $this->report($row, 'failed', $row->action === 'resume' ? 'Not every stopped machine could be started again.' : 'Not every machine stopped.');
            }

            return;
        }
        if ($row->action === 'terminate') {
            $this->acknowledge($row, 'in_progress', 'Every machine is stopped. Deleting the organization\'s resources waits for staff.');
            $row->forceFill(['status' => 'awaiting_staff', 'message' => 'Every machine is stopped; deleting waits for staff.'])->save();

            return;
        }
        $this->report($row, 'completed', null);
    }

    private function report(EnforcementDirective $row, string $result, ?string $message): void
    {
        try {
            $this->acknowledge($row, $result, $message);
        } catch (CloudBillException $exception) {
            if ($exception->status !== 409) {   // 409: CloudBill already has a final state for it; ours stands locally
                report($exception);
            }
        }
        $row->forceFill(['status' => $result, 'message' => $message, 'completed_at' => $result === 'completed' ? now() : null])->save();
    }

    private function acknowledge(EnforcementDirective $row, string $result, ?string $message): void
    {
        $this->cloudBill->post("enforcement-actions/{$row->id}/acknowledge", array_filter(['result' => $result, 'message' => $message]));
    }
}
