<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The organization's billing contacts: CloudBill's customer contacts. CloudBill emails invoices, receipts and payment
 * notices to the primary contact and every contact with the `billing` role (with none, to the customer's email). The
 * portal shows that role as "gets billing emails"; other roles a contact has are kept as they are.
 */
final readonly class InvoiceContacts
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** @return list<array<string, mixed>> active contacts, primary first */
    public function list(BillingProfile $profile): array
    {
        $rows = $this->call(fn (): array => ['data' => $this->cloudBill->get("customers/{$profile->cloudbill_customer_id}/contacts", ['limit' => 50])['data'] ?? []]);
        $active = array_values(array_filter($rows, static fn (mixed $c): bool => is_array($c) && ($c['status'] ?? null) === 'active'));
        usort($active, static fn (array $a, array $b): int => (int) ($b['is_primary'] ?? false) <=> (int) ($a['is_primary'] ?? false));

        return array_map(self::json(...), $active);
    }

    /** @return array<string, mixed> */
    public function create(BillingProfile $profile, string $name, string $email, ?string $phone, bool $billingEmails): array
    {
        return self::json($this->call(fn (): array => $this->cloudBill->post("customers/{$profile->cloudbill_customer_id}/contacts",
            array_filter(['name' => $name, 'email' => $email, 'phone' => $phone, 'roles' => $billingEmails ? ['billing'] : []], static fn ($v) => $v !== null), (string) Str::uuid())));
    }

    /**
     * @param  array{name?: string, email?: string, phone?: string|null, billing_emails?: bool, is_primary?: bool}  $changes
     * @return array<string, mixed>
     */
    public function update(BillingProfile $profile, string $id, array $changes): array
    {
        $contact = $this->find($profile, $id);
        $body = array_intersect_key($changes, ['name' => 1, 'email' => 1, 'phone' => 1]);
        if (array_key_exists('billing_emails', $changes)) {
            $others = array_values(array_diff((array) ($contact['roles'] ?? []), ['billing']));
            $body['roles'] = $changes['billing_emails'] ? [...$others, 'billing'] : $others;
        }
        if (($changes['is_primary'] ?? false) === true) {
            $body['is_primary'] = true;
        }

        return self::json($this->call(fn (): array => $this->cloudBill->patch("customers/{$profile->cloudbill_customer_id}/contacts/{$id}", $body)));
    }

    public function remove(BillingProfile $profile, string $id): void
    {
        if (($this->find($profile, $id)['is_primary'] ?? false) === true) {
            throw new ConflictHttpException('This is the primary contact. Make another contact primary first.');
        }
        $this->call(fn (): array => $this->cloudBill->delete("customers/{$profile->cloudbill_customer_id}/contacts/{$id}"));
    }

    /** @return array<string, mixed> */
    private function find(BillingProfile $profile, string $id): array
    {
        foreach ($this->list($profile) as $contact) {
            if ($contact['id'] === $id) {
                return $contact;
            }
        }
        throw new NotFoundHttpException;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private static function json(array $c): array
    {
        $roles = array_values((array) ($c['roles'] ?? []));
        $primary = ($c['is_primary'] ?? false) === true;

        return ['object' => 'billing_contact', 'id' => $c['id'] ?? null, 'name' => $c['name'] ?? null, 'email' => $c['email'] ?? null, 'phone' => $c['phone'] ?? null,
            'is_primary' => $primary, 'roles' => $roles,
            // The primary contact always gets them (CloudBill's rule).
            'billing_emails' => $primary || in_array('billing', $roles, true)];
    }

    /**
     * CloudBill's answer's `data`; its 404 is ours, its refusals (409/422) a conflict the customer can read.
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
}
