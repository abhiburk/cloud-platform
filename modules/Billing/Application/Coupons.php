<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;

/**
 * Coupon codes at checkout and on the Discounts & credits page (docs/OPEN_ITEMS.md #9). CloudBill checks and applies
 * them; a redeemed coupon's discount is the account's, on the invoices it creates from then on (before tax).
 */
final readonly class Coupons
{
    /** CloudBill's refusals, in the customer's words. */
    public const array REFUSALS = [
        'coupon_invalid' => "That code isn't valid. Check it and try again.",
        'coupon_not_yet_valid' => "That code can't be used yet.",
        'coupon_expired' => 'That code has expired.',
        'coupon_exhausted' => 'That code has been used up.',
        'coupon_limit_reached' => "You've already used that code.",
        'coupon_currency_unsupported' => "That code doesn't apply to your account's currency.",
    ];

    public function __construct(private CloudBillClient $cloudBill, private Prices $prices) {}

    /**
     * An order's lines for a coupon check: what each part costs for its period, before tax (an hourly part for a month).
     *
     * @param  list<PriceReference>  $references
     * @return list<array{key: string, amount: string, offering: string, line_type: string}>
     */
    public function lines(BillingProfile $profile, array $references): array
    {
        $lines = [];
        foreach ($this->prices->periodLines($profile, $references) as $i => $line) {
            $lines[] = ['key' => "l{$i}", 'amount' => $line['amount'], 'offering' => $line['offering'], 'line_type' => $line['charge_type'] === 'usage' ? 'usage' : 'recurring'];
        }

        return $lines;
    }

    /**
     * What a code would take off an order's lines: CloudBill's check (its rules and rounding). Refusals come back on
     * `$field` in plain words. Nothing is redeemed. Without lines, only whether it can be redeemed.
     *
     * @param  list<array{key: string, amount: string, offering: string, line_type: string}>  $lines
     * @return array{code: string, name: string, kind: string, percent_off: string|null, duration: string, duration_periods: int|null, discount: array{amount: string, currency: string}, applies: bool}
     */
    public function preview(BillingProfile $profile, array $lines, string $code, string $field = 'coupon'): array
    {
        $check = $this->call(fn (): array => $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/coupons/check", ['code' => $code, 'lines' => $lines])['data'] ?? [], $field);
        $d = (array) ($check['discount'] ?? []);
        $discount = (array) ($check['total_discount'] ?? []);

        return ['code' => (string) ($check['coupon_code'] ?? $code), 'name' => (string) ($d['name'] ?? 'Discount'), 'kind' => (string) ($d['kind'] ?? 'percentage'),
            'percent_off' => isset($d['percent_off']) ? (string) $d['percent_off'] : null, 'duration' => (string) ($d['duration'] ?? 'once'),
            'duration_periods' => isset($d['duration_periods']) ? (int) $d['duration_periods'] : null,
            'discount' => ['amount' => (string) ($discount['amount'] ?? '0.00'), 'currency' => (string) ($discount['currency'] ?? $check['currency'] ?? '')],
            // Its rules may leave this order out (e.g. only some services): it can still be redeemed, for later invoices.
            'applies' => bccomp(Commitments::number((string) ($discount['amount'] ?? '0')), '0', 2) > 0];
    }

    /**
     * An estimate's coupon part: the preview, and the total after it (`$total` is what the lines add up to).
     *
     * @param  list<array{key: string, amount: string, offering: string, line_type: string}>  $lines
     * @param  array{amount: string, currency: string}  $total
     * @return array{coupon: array<string, mixed>, total_after_coupon: array{amount: string, currency: string}}
     */
    public function forEstimate(BillingProfile $profile, array $lines, array $total, string $code): array
    {
        $coupon = $this->preview($profile, $lines, $code);
        $after = bcsub(Commitments::number($total['amount']), Commitments::number($coupon['discount']['amount']), 2);

        return ['coupon' => $coupon, 'total_after_coupon' => ['amount' => bccomp($after, '0', 2) < 0 ? '0.00' : $after, 'currency' => $total['currency']]];
    }

    /**
     * An estimate's coupon part for an order's references: on what is charged now (a year paid monthly: the first
     * instalment), or nothing without a code.
     *
     * @param  list<PriceReference>  $references
     * @param  array{amount: string, currency: string}|null  $total
     * @param  array{now: array{amount: string, currency: string}}|null  $instalments
     * @return array{coupon?: array<string, mixed>, total_after_coupon?: array{amount: string, currency: string}}
     */
    public function estimatePart(?BillingProfile $profile, ?string $code, array $references, ?array $total, ?array $instalments = null): array
    {
        if ($code === null || trim($code) === '' || $profile === null || ! $profile->isSetUp() || $total === null || $references === []) {
            return [];
        }
        if ($instalments !== null) {
            return $this->forEstimate($profile, [['key' => 'l0', 'amount' => $instalments['now']['amount'], 'offering' => $references[0]->offering, 'line_type' => 'recurring']], $instalments['now'], trim($code));
        }

        return $this->forEstimate($profile, $this->lines($profile, $references), $total, trim($code));
    }

    /**
     * An order with a coupon code: the code is checked first (a bad one stops the order, on `coupon`), the order is
     * placed, then the code is redeemed, before CloudBill bills the order, so its first invoice is discounted. Should
     * redeeming fail after all (used up in between), the order stands and the outcome says why.
     *
     * @template T
     *
     * @param  callable(): T  $order
     * @return array{0: T, 1: array{applied: bool, name?: string, message?: string}|null}
     */
    public function atCheckout(BillingProfile $profile, ?string $code, callable $order): array
    {
        if ($code === null || trim($code) === '') {
            return [$order(), null];
        }
        $code = trim($code);
        $this->preview($profile, [], $code);
        $result = $order();
        try {
            $application = $this->redeem($profile, $code, 'coupon');

            return [$result, ['applied' => true, 'name' => (string) ($application['discount']['name'] ?? 'Discount')]];
        } catch (ValidationException $exception) {
            return [$result, ['applied' => false, 'message' => (string) ($exception->errors()['coupon'][0] ?? 'The code could not be applied.')]];
        }
    }

    /**
     * Redeems a code on the account (a new key per attempt: CloudBill locks the coupon and enforces its limits).
     *
     * @return array<string, mixed> CloudBill's discount application
     */
    public function redeem(BillingProfile $profile, string $code, string $field = 'code'): array
    {
        return $this->call(fn (): array => $this->cloudBill->post("billing-accounts/{$profile->cloudbill_billing_account_id}/coupons", ['code' => $code], 'coupon-'.Str::uuid7()->toString())['data'] ?? [], $field);
    }

    /**
     * @param  callable(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function call(callable $call, string $field): array
    {
        try {
            return $call();
        } catch (CloudBillException $exception) {
            if (isset(self::REFUSALS[$exception->errorCode])) {
                throw ValidationException::withMessages([$field => self::REFUSALS[$exception->errorCode]]);
            }
            throw $exception;
        }
    }
}
