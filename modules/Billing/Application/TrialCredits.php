<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Log;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\KycCheck;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Throwable;

/**
 * The trial credit (CloudBill ADR-0060): asked for once an identity check passes, at most once per person. CloudBill
 * decides the amount and days (its settings) and keeps "once" by the identity key — a keyed hash of who was verified,
 * so the document number never leaves the KYC step. CloudBill unreachable: asked again by the hourly sweep. Its own
 * events tell the members (granted, used up, ended); this sends the "ends in 3 days" reminder CloudBill leaves to
 * platforms.
 */
final readonly class TrialCredits
{
    public const int REMIND_DAYS = 3;

    public function __construct(private CloudBillClient $cloudBill, private Notifier $notifier, private Invoices $invoices) {}

    /** The key CloudBill keeps "once per person" by: keyed with the app's secret, so it can't be reversed or guessed. */
    public static function identity(string $method, string $subject): string
    {
        return hash_hmac('sha256', $method.':'.mb_strtoupper(trim($subject)), (string) config('app.key'));
    }

    public function ask(BillingProfile $profile, KycCheck $check): void
    {
        if (! $profile->isSetUp() || $check->status !== 'verified' || $check->identity_hash === null || in_array($profile->trial_credit_status, ['granted', 'refused'], true)) {
            return;
        }
        try {
            $credit = $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/trial-credit", ['identity_key' => $check->identity_hash])['data'] ?? [];
            $profile->forceFill(['trial_credit_status' => 'granted', 'trial_credit_expires_at' => is_string($credit['expires_at'] ?? null) ? $credit['expires_at'] : null])->save();
        } catch (CloudBillException $exception) {
            if ($exception->status === 422) {
                // Used before by this person or account, or no trial offered: final, nothing to tell.
                Log::info('Trial credit refused', ['organization' => $profile->organization_id, 'reason' => $exception->getMessage()]);
                $profile->forceFill(['trial_credit_status' => 'refused'])->save();

                return;
            }
            report($exception);
            $profile->forceFill(['trial_credit_status' => 'pending'])->save();
        }
    }

    /** Hourly: asks again where CloudBill could not be reached; reminds three days before a trial with credit left ends. */
    public function sweep(): void
    {
        foreach (BillingProfile::query()->where('trial_credit_status', 'pending')->get() as $profile) {
            $check = KycCheck::query()->where('organization_id', $profile->organization_id)->where('status', 'verified')->whereNotNull('identity_hash')->latest()->first();
            if ($check !== null) {
                $this->ask($profile, $check);
            }
        }
        $soon = BillingProfile::query()->where('trial_credit_status', 'granted')->whereNull('trial_reminded_at')
            ->where('trial_credit_expires_at', '>', now())->where('trial_credit_expires_at', '<=', now()->addDays(self::REMIND_DAYS))->get();
        foreach ($soon as $profile) {
            try {
                $left = $this->left($profile);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }
            $profile->forceFill(['trial_reminded_at' => now()])->save();
            $organization = Organization::query()->find($profile->organization_id);
            if ($organization !== null && $left !== null && bccomp($left['amount'], '0', 2) > 0) {
                $this->notifier->toMembers($organization, new PortalMessage(Category::Billing, 'Your trial credit ends soon',
                    "{$left['currency']} {$left['amount']} of trial credit is left until ".$profile->trial_credit_expires_at?->timezone($this->invoices->timezone($profile))->format('j M Y, H:i').
                    '. After that, charges come from your wallet: add funds to keep things running.', $profile->payment_model === 'prepaid' ? '/billing/add-funds' : '/billing', 'warning',
                    $organization->id, true, template: 'billing.trial_ending', vars: ['amount' => "{$left['currency']} {$left['amount']}",
                        'ends_at' => (string) $profile->trial_credit_expires_at?->timezone($this->invoices->timezone($profile))->format('j M Y, H:i')]), Permission::ViewBilling);
            }
        }
    }

    /**
     * What is left of the trial (its credit and any given back with it), or null without one.
     *
     * @return array{amount: numeric-string, currency: string, expires_at: string|null}|null
     */
    public function left(BillingProfile $profile): ?array
    {
        if ($profile->trial_credit_status !== 'granted' || ! $profile->isSetUp()) {
            return null;
        }
        $credits = $this->cloudBill->get("billing-accounts/{$profile->cloudbill_billing_account_id}/promotional-credits")['data'] ?? [];
        $total = '0.00';
        $currency = (string) $profile->currency;
        $until = null;
        foreach (is_array($credits) ? $credits : [] as $c) {
            $remaining = is_array($c) && is_string($c['remaining'] ?? null) && is_numeric($c['remaining']) ? $c['remaining'] : null;
            if ($remaining !== null && in_array($c['kind'] ?? null, ['trial', 'given_back'], true) && ($c['status'] ?? null) === 'active') {
                $total = bcadd($total, $remaining, 2);
                $currency = (string) ($c['currency'] ?? $currency);
                $until = max($until ?? '', (string) ($c['expires_at'] ?? '')) ?: null;
            }
        }

        return ['amount' => $total, 'currency' => $currency, 'expires_at' => $until ?? $profile->trial_credit_expires_at?->toIso8601ZuluString()];
    }
}
