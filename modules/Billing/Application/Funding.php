<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;

/**
 * Paying in: a wallet top-up (prepaid) or saving a card / UPI AutoPay (pay later), both on CloudBill's hosted pages
 * (contract §12.7, ADR-0046). Coming back from those pages proves nothing: readiness follows CloudBill's confirmation.
 */
final readonly class Funding
{
    public function __construct(private CloudBillClient $cloudBill, private BillingRequirements $requirements) {}

    /**
     * The smallest top-up: CloudBill's top-up minimum, and for the first one also the balance needed to be ready.
     * Decimal strings compared with bcmath; no floats for money.
     *
     * @return numeric-string
     */
    public function minimumTopUp(string $currency, bool $first = true): string
    {
        $amounts = array_filter([
            $this->amountFor('wallet.top_up_minimums', $currency),
            $first ? $this->amountFor('billing_accounts.ready_minimum_balance', $currency) : null,
        ]);
        $minimum = '1.00';
        foreach ($amounts as $amount) {
            if (bccomp($amount, $minimum, 4) > 0) {
                $minimum = $amount;
            }
        }

        return bcadd($minimum, '0', 2);
    }

    /**
     * LOCAL DEVELOPMENT ONLY: saves a test card in CloudBill, standing in for the hosted card-setup page. Top-ups are
     * not simulated: a seller that taxes at top-up needs a real payment (and its tax invoice), and CloudBill's hosted
     * page confirms a Razorpay test-mode payment with Razorpay as soon as the payer comes back.
     */
    public function simulateSavedCard(BillingProfile $profile): void
    {
        if (! app()->isLocal()) {
            throw new \LogicException('Payment simulation exists only in local development.');
        }
        $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/payment-methods", ['provider' => 'razorpay', 'provider_method_ref' => 'token_sim_'.Str::lower(Str::random(12)),
            'type' => 'card', 'display_brand' => 'visa', 'display_last4' => '4242', 'expiry_month' => 12, 'expiry_year' => (int) date('Y') + 3, 'is_default' => true], (string) Str::uuid());
    }

    /** @return numeric-string|null the balance CloudBill needs to keep a prepaid account ready */
    public function readyMinimum(string $currency): ?string
    {
        return $this->amountFor('billing_accounts.ready_minimum_balance', $currency);
    }

    /** @return numeric-string|null */
    public function startingCreditLimit(string $currency): ?string
    {
        return $this->amountFor('billing_accounts.postpaid_default_credit_limit', $currency);
    }

    /** @return array{url: string, amount: mixed, tax: mixed, total: mixed, expires_at: mixed} */
    public function topUpLink(BillingProfile $profile, string $amount): array
    {
        // The first top-up (during onboarding) must also make the account ready; later ones only meet CloudBill's minimum
        // and come back to Billing → Add funds instead of onboarding.
        $first = ! $profile->ready_for_service;
        $minimum = $this->minimumTopUp((string) $profile->currency, $first);
        if (! is_numeric($amount) || bccomp($amount, $minimum, 4) < 0) {
            throw ValidationException::withMessages(['amount' => ($first ? 'The smallest first top-up is ' : 'The smallest top-up is ')."{$profile->currency} {$minimum}."]);
        }
        $data = $this->post("billing-accounts/{$profile->cloudbill_billing_account_id}/wallet/top-up-links", [
            'amount' => $amount, 'return_url' => $first ? $this->returnUrl('top-up') : rtrim(config()->string('app.frontend_url'), '/').'/billing/add-funds?returned=top-up', 'expires_in_hours' => 24,
        ], 'amount');

        return ['url' => (string) ($data['url'] ?? ''), 'amount' => $data['amount'] ?? null, 'tax' => $data['tax'] ?? null, 'total' => $data['total'] ?? null, 'expires_at' => $data['expires_at'] ?? null];
    }

    /**
     * @param  'card'|'upi_autopay'  $type
     * @return array{url: string, type: string, expires_at: mixed}
     */
    public function paymentMethodLink(BillingProfile $profile, string $type, string $returnPath = '/onboarding'): array
    {
        $data = $this->post("billing-accounts/{$profile->cloudbill_billing_account_id}/payment-methods/setup-links", [
            'type' => $type, 'return_url' => $this->returnUrl('payment-method', $returnPath), 'expires_in_hours' => 24,
        ], 'type');

        return ['url' => (string) ($data['url'] ?? ''), 'type' => $type, 'expires_at' => $data['expires_at'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body, string $field): array
    {
        try {
            $result = $this->cloudBill->post($path, $body);
        } catch (CloudBillException $exception) {
            if ($exception->isValidation()) {
                // return_url problems are our configuration, not the customer's input.
                $messages = array_merge(...array_values($exception->fieldErrors ?: [[$exception->getMessage()]]));
                throw ValidationException::withMessages([$field => $messages]);
            }
            throw $exception;
        }

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }

    private function returnUrl(string $what, string $path = '/onboarding'): string
    {
        return rtrim(config()->string('app.frontend_url'), '/').$path.'?returned='.$what;
    }

    /** @return numeric-string|null */
    private function amountFor(string $setting, string $currency): ?string
    {
        $values = $this->requirements->setting($setting);
        $value = is_array($values) ? ($values[$currency] ?? null) : null;

        return is_string($value) && is_numeric($value) ? $value : null;
    }
}
