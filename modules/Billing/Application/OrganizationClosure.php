<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Closing an organization (docs/CUSTOMER_PLAN.md §6). The owner asks once nothing is left (no machines, volumes or
 * networks, nothing due); it closes after GRACE_DAYS, cancellable until then. Closing removes every member (and their
 * API tokens). The CloudBill billing account closes once its wallet is empty: a remaining balance is refunded by staff
 * (CloudBill's final refund, to where the money came from), then `finishBilling` closes it.
 */
final readonly class OrganizationClosure
{
    public const int GRACE_DAYS = 7;

    public function __construct(private CloudBillClient $cloudBill, private Balance $balance, private Invoices $invoices, private Spend $spend, private Notifier $notifier) {}

    /**
     * What stands in the way, and what happens to the money.
     *
     * @return array{resources: int, due: array{count: int, amount: mixed}|null, unbilled: mixed, wallet: mixed, blockers: list<string>}
     */
    public function check(Organization $organization): array
    {
        // shortcut: reads the resource tables directly, as Projects::counts does.
        $resources = 0;
        foreach (Projects::RESOURCES as $table => $gone) {
            $resources += DB::table($table)->where('organization_id', $organization->id)->whereNotIn('status', $gone)->count();
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $due = $unbilled = $wallet = null;
        if ($profile?->isSetUp()) {
            $due = $this->invoices->due($profile);
            $balance = $this->balance->of($profile);
            $wallet = $balance['wallet']['available'] ?? null;
            if ($profile->payment_model === 'postpaid') {
                $unbilled = $this->spend->of($profile)['total'];
            }
        }
        $blockers = [];
        if ($resources > 0) {
            $blockers[] = "Destroy or delete its {$resources} ".($resources === 1 ? 'resource' : 'resources').' first (machines, volumes and networks).';
        }
        if (($due['count'] ?? 0) > 0) {
            $blockers[] = 'Pay what is due first.';
        }
        if (is_array($unbilled) && self::positive($unbilled['amount'])) {
            $blockers[] = 'Charges since the last invoice are still to be billed: close after paying the next invoice.';
        }

        return ['resources' => $resources, 'due' => $due, 'unbilled' => $unbilled, 'wallet' => $wallet, 'blockers' => $blockers];
    }

    public function request(Organization $organization, User $owner): Organization
    {
        if ($organization->closed_at !== null || $organization->isClosing()) {
            return $organization;
        }
        $blockers = $this->check($organization)['blockers'];
        if ($blockers !== []) {
            throw new ConflictHttpException(implode(' ', $blockers));
        }
        $organization->forceFill(['close_requested_at' => now(), 'close_requested_by' => $owner->id, 'close_after' => now()->addDays(self::GRACE_DAYS)])->save();
        $when = $organization->close_after?->toFormattedDayDateString();
        $this->notifier->toMembers($organization, new PortalMessage(Category::Team, "{$organization->name} will close on {$when}",
            "{$owner->name} asked to close {$organization->name}. On {$when} everyone loses access. The owner can cancel until then.", '/organization/settings', 'warning', $organization->id, template: 'closure.scheduled', vars: ['when' => $when, 'owner' => $owner->name]),
            except: $owner->id);
        // The owner's own message carries a one-click link that cancels closing, valid until the closing date.
        // Signed on the path only, so it holds whatever host the portal is reached on; only in the email (never the inbox).
        $link = URL::temporarySignedRoute('closure.cancel-from-email', $organization->close_after ?? now()->addDays(self::GRACE_DAYS), ['organization' => $organization->id], absolute: false);
        $this->notifier->toUser($owner, new PortalMessage(Category::Team, "{$organization->name} will close on {$when}",
            "On {$when} everyone loses access. Changed your mind? Cancel closing until then: with the button below, or in Organization settings.",
            '/organization/settings/close', 'warning', $organization->id, emailAction: ['Cancel closing', $link], template: 'closure.scheduled_owner', vars: ['when' => $when]));

        return $organization;
    }

    public function cancel(Organization $organization, User $owner): Organization
    {
        if (! $organization->isClosing()) {
            return $organization;
        }
        $organization->forceFill(['close_requested_at' => null, 'close_requested_by' => null, 'close_after' => null])->save();
        $this->notifier->toMembers($organization, new PortalMessage(Category::Team, "{$organization->name} stays open",
            "{$owner->name} cancelled closing {$organization->name}.", '/organization/settings', 'success', $organization->id, template: 'closure.cancelled', vars: ['owner' => $owner->name]));

        return $organization;
    }

    /**
     * Closes organizations whose grace period is over (checking again: something new keeps it open and the owner hears
     * why), and closes the billing accounts of closed ones whose wallets are empty. Returns how many changed.
     */
    public function run(): int
    {
        $changed = 0;
        foreach (Organization::query()->whereNull('closed_at')->where('close_after', '<=', now())->get() as $organization) {
            try {
                $changed += $this->close($organization) ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        foreach (Organization::query()->whereNotNull('closed_at')->whereNull('billing_closed_at')->get() as $organization) {
            try {
                $changed += $this->finishBilling($organization) ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $changed;
    }

    /** Staff: refunds the closed organization's whole wallet to the payments that funded it (CloudBill's final refund). */
    public function refundWallet(Organization $organization, string $staffName): void
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $result = $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/wallet/final-refund",
            ['reason' => "Organization {$organization->account_number} closed; refunded by {$staffName}"], "final-refund:{$organization->id}")['data'] ?? [];
        $organization->forceFill(['final_refund' => is_array($result) ? $result : []])->save();
    }

    private function close(Organization $organization): bool
    {
        $owner = Member::query()->where('organization_id', $organization->id)->where('role', 'owner')->with('user')->first()?->user;
        $blockers = $this->check($organization)['blockers'];
        if ($blockers !== []) {
            $organization->forceFill(['close_requested_at' => null, 'close_requested_by' => null, 'close_after' => null])->save();
            if ($owner !== null) {
                $this->notifier->toUser($owner, new PortalMessage(Category::Team, "{$organization->name} was not closed",
                    'It could not close: '.implode(' ', $blockers).' Ask again once that is done.', '/organization/settings', 'danger', $organization->id, template: 'closure.not_closed', vars: ['reasons' => implode(' ', $blockers)]));
            }

            return false;
        }
        $this->notifier->toMembers($organization, new PortalMessage(Category::Team, "{$organization->name} is closed",
            "{$organization->name} was closed as its owner asked. Invoices stay available from support for as long as the law requires.", null, 'info', $organization->id, template: 'closure.closed'));
        DB::transaction(function () use ($organization): void {
            $members = Member::query()->where('organization_id', $organization->id)->get();
            PersonalAccessToken::query()->where('organization_id', $organization->id)->delete();
            $organization->invitations()->delete();
            Member::query()->where('organization_id', $organization->id)->delete();
            foreach ($members as $member) {
                $user = User::query()->whereKey($member->user_id)->first();
                if ($user !== null && $user->current_organization_id === $organization->id) {
                    $user->forceFill(['current_organization_id' => Member::query()->where('user_id', $user->id)->orderBy('created_at')->value('organization_id')])->save();
                }
            }
            $organization->forceFill(['closed_at' => now()])->save();
        });
        $this->finishBilling($organization);

        return true;
    }

    /** A decimal amount above zero (CloudBill's amounts are decimal strings; never floats). */
    private static function positive(mixed $amount): bool
    {
        return is_string($amount) && is_numeric($amount) && bccomp($amount, '0', 4) > 0;
    }

    /** Closes the CloudBill billing account once nothing is left in the wallet (staff refund a balance first). */
    private function finishBilling(Organization $organization): bool
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($profile === null || ! $profile->isSetUp()) {
            $organization->forceFill(['billing_closed_at' => now()])->save();

            return true;
        }
        $wallet = $this->balance->of($profile)['wallet']['available']['amount'] ?? '0';
        if (self::positive($wallet)) {
            return false;   // waits for staff to refund it
        }
        $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/close",
            ['reason' => "Organization {$organization->account_number} closed by its owner"], 'close:'.$organization->id);
        $organization->forceFill(['billing_closed_at' => now()])->save();

        return true;
    }
}
