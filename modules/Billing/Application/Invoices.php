<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Http\FilteredPage;
use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An organization's invoices and credit notes, read live from CloudBill for its billing account. Every document is
 * checked against the account before it is shown, so a filter CloudBill ignored could never show another customer's
 * document. Drafts (still changing) are never shown. Amounts are CloudBill's decimal strings, passed through untouched.
 */
final readonly class Invoices
{
    public function __construct(private CloudBillClient $cloudBill, private Cache $cache) {}

    /** The billing account's time zone (the seller's): invoice periods and dates are in it, as on the PDF. */
    public function timezone(BillingProfile $profile): string
    {
        $account = $this->account($profile);

        return (string) $this->cache->remember("billing.timezone.{$account}", 86400, function () use ($account): string {
            try {
                $tz = $this->cloudBill->get("billing-accounts/{$account}")['data']['timezone'] ?? null;
            } catch (CloudBillException) {
                $tz = null;
            }

            return is_string($tz) && $tz !== '' ? $tz : 'UTC';
        });
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} newest first, 10 a page */
    public function list(BillingProfile $profile, ?string $status = null, ?string $cursor = null, int $limit = FilteredPage::PER_PAGE): array
    {
        $page = $this->cloudBill->get('invoices', array_filter(['billing_account_id' => $this->account($profile), 'status' => $status, 'sort' => '-id',
            'limit' => $limit, 'cursor' => $cursor], static fn ($v): bool => $v !== null));
        $mine = array_filter(is_array($page['data'] ?? null) ? $page['data'] : [], fn (mixed $i): bool => is_array($i) && $this->visible($profile, $i));

        $tz = $this->timezone($profile);

        return ['data' => array_values(array_map(static fn (array $i): array => [...self::summary($i), 'timezone' => $tz], $mine)),
            'next_cursor' => ($page['meta']['has_more'] ?? false) === true && is_string($page['meta']['next_cursor'] ?? null) ? $page['meta']['next_cursor'] : null];
    }

    /** @return array<string, mixed> the invoice with its lines, tax summary, parties and credit notes */
    public function show(BillingProfile $profile, string $id): array
    {
        $invoice = $this->find($profile, $id);
        $notes = $this->cloudBill->get('credit-notes', ['billing_account_id' => $this->account($profile), 'invoice_id' => $invoice['id'], 'limit' => 50])['data'] ?? [];
        $notes = array_filter(is_array($notes) ? $notes : [], fn (mixed $n): bool => is_array($n) && ($n['billing_account_id'] ?? null) === $this->account($profile));

        return [...self::summary($invoice), 'timezone' => $this->timezone($profile), ...self::detail($invoice), 'credit_notes' => array_values(array_map(static fn (array $n): array => [
            'id' => $n['id'], 'number' => $n['number'] ?? null, 'reason' => $n['reason'] ?? null, 'total' => $n['total'] ?? null, 'issued_at' => $n['issued_at'] ?? $n['issue_date'] ?? null,
        ], $notes))];
    }

    /** The invoice's PDF, or a credit note's when `$creditNoteId` is given (it must belong to this invoice). */
    public function pdf(BillingProfile $profile, string $id, ?string $creditNoteId = null): string
    {
        $invoice = $this->find($profile, $id);
        if ($creditNoteId === null) {
            return $this->cloudBill->download("invoices/{$invoice['id']}/pdf");
        }
        $note = $this->get("credit-notes/{$creditNoteId}");
        if (($note['invoice_id'] ?? null) !== $invoice['id'] || ($note['billing_account_id'] ?? null) !== $this->account($profile)) {
            throw new NotFoundHttpException;
        }

        return $this->cloudBill->download("credit-notes/{$creditNoteId}/pdf");
    }

    /** @return array{url: string, expires_at: string|null} CloudBill's hosted page to pay what is due */
    public function paymentLink(BillingProfile $profile, string $id): array
    {
        $invoice = $this->find($profile, $id);
        if (($invoice['status'] ?? null) !== 'open' || bccomp(self::decimal($invoice['amount_due'] ?? null), '0', 2) <= 0) {
            throw new ConflictHttpException('Nothing is due on this invoice.');
        }
        // One link per invoice per hour: retries and double clicks get the same link.
        $link = $this->cloudBill->post("invoices/{$invoice['id']}/payment-link", [], "pay-link:{$invoice['id']}:".now()->format('YmdH'))['data'] ?? [];

        return ['url' => (string) ($link['url'] ?? ''), 'expires_at' => is_string($link['expires_at'] ?? null) ? $link['expires_at'] : null];
    }

    /**
     * Open invoices: how many and how much is due (one currency per account).
     *
     * @return array{count: int, amount: array{amount: string, currency: string}}
     */
    public function due(BillingProfile $profile): array
    {
        $open = $this->list($profile, 'open', null, 100)['data'];
        $total = '0.00';
        foreach ($open as $i) {
            $total = bcadd($total, self::decimal($i['amount_due']['amount']), 2);
        }

        return ['count' => count($open), 'amount' => ['amount' => $total, 'currency' => (string) ($open[0]['currency'] ?? $profile->currency)]];
    }

    /** @param array<string, mixed> $i */
    private function visible(BillingProfile $profile, array $i): bool
    {
        return ($i['billing_account_id'] ?? null) === $this->account($profile) && ($i['status'] ?? 'draft') !== 'draft';
    }

    /** @return array<string, mixed> */
    private function find(BillingProfile $profile, string $id): array
    {
        $invoice = $this->get("invoices/{$id}");

        return $this->visible($profile, $invoice) ? $invoice : throw new NotFoundHttpException;
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        try {
            $data = $this->cloudBill->get($path)['data'] ?? null;
        } catch (CloudBillException $exception) {
            throw $exception->status === 404 ? new NotFoundHttpException : $exception;
        }

        return is_array($data) ? $data : throw new NotFoundHttpException;
    }

    private function account(BillingProfile $profile): string
    {
        return (string) $profile->cloudbill_billing_account_id;
    }

    /**
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>
     */
    private static function summary(array $i): array
    {
        $money = static fn (string $key): array => ['amount' => self::decimal($i[$key] ?? null), 'currency' => (string) $i['currency']];

        return [
            'object' => 'invoice', 'id' => $i['id'], 'number' => $i['number'] ?? null, 'status' => $i['status'], 'kind' => $i['kind'] ?? null, 'currency' => $i['currency'],
            'period' => $i['period'] ?? null, 'issue_date' => $i['issue_date'] ?? null, 'due_date' => $i['due_date'] ?? null, 'paid_at' => $i['paid_at'] ?? null,
            'subtotal' => $money('subtotal'), 'discount_total' => $money('discount_total'), 'tax_total' => $money('tax_total'), 'total' => $money('total'),
            'prepaid_settled' => $money('prepaid_settled_total'), 'amount_paid' => $money('amount_paid'), 'amount_credited' => $money('amount_credited'), 'amount_due' => $money('amount_due'),
        ];
    }

    /**
     * Lines, a tax summary per rate (CloudBill's own amounts, added with bcmath) and the parties.
     *
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>
     */
    private static function detail(array $i): array
    {
        $taxes = [];
        $lines = [];
        foreach (is_array($i['items'] ?? null) ? $i['items'] : [] as $item) {
            $lineTaxes = [];
            foreach (is_array($item['taxes'] ?? null) ? $item['taxes'] : [] as $t) {
                $name = (string) ($t['rate_name'] ?? strtoupper((string) ($t['tax_type'] ?? 'tax')).' '.bcmul(self::decimal($t['rate'] ?? null, 6), '100', 2).'%');
                $taxes[$name] = ['name' => $name, 'taxable' => bcadd($taxes[$name]['taxable'] ?? '0', self::decimal($t['taxable_amount'] ?? null), 2),
                    'amount' => bcadd($taxes[$name]['amount'] ?? '0', self::decimal($t['tax_amount'] ?? null), 2)];
                $lineTaxes[] = ['name' => $name, 'amount' => self::decimal($t['tax_amount'] ?? null)];
            }
            $lines[] = ['description' => $item['description'] ?? '', 'type' => $item['line_type'] ?? null, 'period' => $item['period'] ?? null, 'quantity' => $item['quantity'] ?? null,
                'unit_amount' => $item['unit_amount'] ?? null, 'amount' => self::decimal($item['amount'] ?? null), 'discount' => self::decimal($item['discount_amount'] ?? null),
                'tax' => self::decimal($item['tax_amount'] ?? null), 'total' => self::decimal($item['total'] ?? null), 'taxes' => $lineTaxes];
        }

        return ['lines' => $lines, 'taxes' => array_values($taxes), 'tax_status' => $i['tax_status'] ?? null, 'tax_notes' => $i['tax_notes'] ?? [],
            'seller' => $i['seller'] ?? null, 'buyer' => $i['buyer'] ?? null];
    }

    /** @return numeric-string CloudBill's decimal string (never a float); zero when missing */
    private static function decimal(mixed $value, int $scale = 2): string
    {
        return is_string($value) && is_numeric($value) ? bcadd($value, '0', $scale) : bcadd('0', '0', $scale);
    }
}
