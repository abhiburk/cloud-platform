<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cards and UPI AutoPay mandates saved at the payment gateway through CloudBill's hosted setup page. CloudBill keeps the
 * gateway tokens; the portal shows brand, last four and expiry only. Every method is checked against the account first.
 */
final readonly class PaymentMethods
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** @return list<array<string, mixed>> active methods, the default first */
    public function list(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $rows = $this->cloudBill->get("billing-accounts/{$account}/payment-methods", ['limit' => 50])['data'] ?? [];
        $mine = array_values(array_filter(is_array($rows) ? $rows : [], static fn (mixed $m): bool => is_array($m) && ($m['billing_account_id'] ?? null) === $account));
        usort($mine, static fn (array $a, array $b): int => ($b['is_default'] ?? false) <=> ($a['is_default'] ?? false));

        return array_map(self::json(...), $mine);
    }

    /** @return array<string, mixed> */
    public function makeDefault(BillingProfile $profile, string $id): array
    {
        $this->find($profile, $id);

        return self::json($this->call(fn (): array => $this->cloudBill->patch("payment-methods/{$id}", ['is_default' => true])));
    }

    /** Removes the method: CloudBill revokes it and stops charging it. */
    public function remove(BillingProfile $profile, string $id): void
    {
        $this->find($profile, $id);
        $this->call(fn (): array => $this->cloudBill->post("payment-methods/{$id}/revoke", ['reason' => 'Removed by the customer in the portal']));
    }

    /** @return array<string, mixed> */
    private function find(BillingProfile $profile, string $id): array
    {
        $method = $this->call(fn (): array => $this->cloudBill->get("payment-methods/{$id}"));

        return ($method['billing_account_id'] ?? null) === $profile->cloudbill_billing_account_id && ($method['status'] ?? null) === 'active'
            ? $method : throw new NotFoundHttpException;
    }

    /**
     * CloudBill's answer's `data`; its 404 is ours, its refusals (409/422) are a conflict the customer can read.
     *
     * @param  callable(): array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        try {
            $data = $request()['data'] ?? null;
        } catch (CloudBillException $exception) {
            throw match (true) {
                $exception->status === 404 => new NotFoundHttpException,
                in_array($exception->status, [409, 422], true) => new ConflictHttpException($exception->getMessage()),
                default => $exception,
            };
        }

        return is_array($data) ? $data : throw new NotFoundHttpException;
    }

    /**
     * @param  array<string, mixed>  $m
     * @return array<string, mixed>
     */
    private static function json(array $m): array
    {
        return ['object' => 'payment_method', 'id' => $m['id'], 'type' => $m['type'] ?? null, 'brand' => $m['display_brand'] ?? null, 'last4' => $m['display_last4'] ?? null,
            'expiry_month' => $m['expiry_month'] ?? null, 'expiry_year' => $m['expiry_year'] ?? null, 'mandate' => $m['mandate'] ?? null,
            'is_default' => ($m['is_default'] ?? false) === true, 'status' => $m['status'] ?? null, 'added_at' => $m['created_at'] ?? null];
    }
}
