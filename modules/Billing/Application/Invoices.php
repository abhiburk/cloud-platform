<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Http\FilteredPage;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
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

    /** Document types: tax invoices (top-ups, invoices, instalments) and usage statements (prepaid usage; not tax invoices). */
    public const array TYPES = ['tax' => 'periodic,prepayment,installment', 'statements' => 'statement'];

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} newest first, 10 a page */
    public function list(BillingProfile $profile, ?string $status = null, ?string $cursor = null, int $limit = FilteredPage::PER_PAGE, ?string $type = null, ?string $search = null): array
    {
        $page = $this->cloudBill->get('invoices', array_filter(['billing_account_id' => $this->account($profile), 'status' => $status, 'kind' => self::TYPES[$type] ?? null, 'q' => $search, 'sort' => '-id',
            'limit' => $limit, 'cursor' => $cursor], static fn ($v): bool => $v !== null && $v !== ''));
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

        $detail = self::detail($invoice);
        [$detail['lines'], $detail['groups']] = self::groups($detail['lines']);
        // TDS (India, businesses): what was recorded, and whether more can be.
        $detail['tax_withholdings'] = $this->withholdings($profile, (string) $invoice['id']);
        $detail['tds_available'] = $profile->country_code === 'IN' && $profile->customer_type === 'business' && ($invoice['status'] ?? null) === 'open'
            && bccomp(self::decimal($invoice['amount_due'] ?? null), '0', 2) > 0;

        return [...self::summary($invoice), 'timezone' => $this->timezone($profile), ...$detail, 'credit_notes' => array_values(array_map(static fn (array $n): array => [
            'id' => $n['id'], 'number' => $n['number'] ?? null, 'reason' => $n['reason'] ?? null, 'total' => $n['total'] ?? null, 'issued_at' => $n['issued_at'] ?? $n['issue_date'] ?? null,
        ], $notes))];
    }

    /**
     * The invoice's lines by resource, as the portal knows them: a machine (with its IPv4 and licence), a volume, a
     * network, each with its project and total; lines of no resource (a top-up, an adjustment) under "other". Each line
     * gets its `part` and `group`.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function groups(array $lines): array
    {
        $groups = [];
        foreach ($lines as $n => $line) {
            $resource = $line['resource'];
            [$kind, $part] = is_array($resource) && is_string($resource['type'] ?? null) && is_string($resource['external_id'] ?? null)
                ? Spend::kindOf($resource['type']) : ['other', null];
            $key = $kind === 'other' ? 'other' : "{$kind}:{$resource['external_id']}";
            $groups[$key] ??= ['key' => $key, 'kind' => $kind, 'id' => $kind === 'other' ? null : $resource['external_id'],
                'name' => $kind === 'other' ? null : ($resource['name'] ?? null), 'project' => null, 'amount' => '0.00', 'total' => '0.00', 'lines' => []];
            $groups[$key]['amount'] = bcadd($groups[$key]['amount'], self::decimal($line['amount']), 2);
            $groups[$key]['total'] = bcadd($groups[$key]['total'], self::decimal($line['total']), 2);
            $groups[$key]['lines'][] = $n;
            $lines[$n] = [...$line, 'part' => $part, 'group' => $key];
        }
        // The portal's own names and projects (resources it no longer has keep CloudBill's name).
        foreach (ResourceDirectory::describe(array_keys($groups)) as $key => $known) {
            if (isset($groups[$key])) {
                $groups[$key]['name'] = $known['name'];
                $groups[$key]['project'] = $known['project'];
            }
        }
        $groups = array_values($groups);
        // By project, then the costliest first; "other" last.
        usort($groups, static fn (array $a, array $b): int => [$a['kind'] === 'other', $a['project']['name'] ?? "\u{FFFF}"] <=> [$b['kind'] === 'other', $b['project']['name'] ?? "\u{FFFF}"]
            ?: bccomp($b['total'], $a['total'], 2));

        return [$lines, $groups];
    }

    /** @return list<array<string, mixed>> tax withheld by the customer on this invoice (TDS, ADR-0051), newest first */
    public function withholdings(BillingProfile $profile, string $invoiceId): array
    {
        $rows = $this->cloudBill->get('tax-withholdings', ['billing_account_id' => $this->account($profile), 'invoice_id' => $invoiceId, 'limit' => 50])['data'] ?? [];

        return array_values(array_map(static fn (array $w): array => array_intersect_key($w, array_flip(['id', 'amount', 'section', 'deducted_on', 'status', 'certificate_number', 'certificate_received_on', 'note'])),
            array_filter(is_array($rows) ? $rows : [], fn (mixed $w): bool => is_array($w) && ($w['billing_account_id'] ?? null) === $this->account($profile) && ($w['invoice_id'] ?? null) === $invoiceId)));
    }

    /**
     * The customer deducted tax at source (TDS) when paying this open invoice: recorded with CloudBill, which counts it
     * toward the invoice (never more than is due). The rest is paid as usual.
     *
     * @param  array{amount: string, section?: string|null, deducted_on?: string|null, note?: string|null}  $input
     * @return array<string, mixed>
     */
    public function recordWithholding(BillingProfile $profile, string $invoiceId, array $input): array
    {
        $invoice = $this->find($profile, $invoiceId);
        if (($invoice['status'] ?? null) !== 'open') {
            throw new ConflictHttpException('TDS can be recorded on an invoice that is still due.');
        }
        if (bccomp(self::decimal($input['amount']), self::decimal($invoice['amount_due'] ?? null), 2) > 0) {
            throw new ConflictHttpException("That is more than is due on this invoice ({$invoice['amount_due']}).");
        }
        try {
            return $this->cloudBill->post("invoices/{$invoice['id']}/tax-withholdings", array_filter($input, static fn ($v) => $v !== null && $v !== ''), (string) Str::uuid())['data'] ?? [];
        } catch (CloudBillException $exception) {
            throw in_array($exception->status, [409, 422], true) ? new ConflictHttpException($exception->getMessage()) : $exception;
        }
    }

    /**
     * Form 16A arrived: its number and date, on a withholding of this account.
     *
     * @return array<string, mixed>
     */
    public function withholdingCertificate(BillingProfile $profile, string $id, string $number, string $receivedOn): array
    {
        $rows = $this->cloudBill->get('tax-withholdings', ['billing_account_id' => $this->account($profile), 'limit' => 100])['data'] ?? [];
        $mine = collect(is_array($rows) ? $rows : [])->first(fn (mixed $w): bool => is_array($w) && ($w['id'] ?? null) === $id && ($w['billing_account_id'] ?? null) === $this->account($profile));
        if ($mine === null) {
            throw new NotFoundHttpException;
        }
        try {
            return $this->cloudBill->post("tax-withholdings/{$id}/certificate", ['certificate_number' => $number, 'received_on' => $receivedOn])['data'] ?? [];
        } catch (CloudBillException $exception) {
            throw in_array($exception->status, [409, 422], true) ? new ConflictHttpException($exception->getMessage()) : $exception;
        }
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
     * The account's debit notes (extra charges added to an invoice after it was issued), newest first: a payable
     * document with its own due date, like an invoice.
     *
     * @return list<array{id: string, number: string|null, invoice_id: string|null, invoice_number: string|null, status: string, reason: string|null,
     *     issue_date: string|null, due_date: string|null, total: array{amount: string, currency: string}, amount_due: array{amount: string, currency: string},
     *     paid_at: string|null, timezone: string}>
     */
    public function debitNotes(BillingProfile $profile): array
    {
        $timezone = $this->timezone($profile);
        $notes = array_values(array_filter($this->cloudBill->get('debit-notes', ['billing_account_id' => $this->account($profile), 'sort' => '-id', 'limit' => 50])['data'] ?? [],
            fn (mixed $n): bool => is_array($n) && ($n['billing_account_id'] ?? null) === $this->account($profile) && ($n['status'] ?? 'draft') !== 'draft'));
        $numbers = [];
        foreach (array_unique(array_filter(array_column($notes, 'invoice_id'), 'is_string')) as $invoiceId) {
            try {
                $numbers[$invoiceId] = $this->get("invoices/{$invoiceId}")['number'] ?? null;
            } catch (NotFoundHttpException) {
                $numbers[$invoiceId] = null;
            }
        }
        $money = fn (mixed $v, array $n): array => ['amount' => self::decimal($v), 'currency' => (string) ($n['currency'] ?? $profile->currency)];

        return array_map(fn (array $n): array => ['id' => (string) $n['id'], 'number' => $n['number'] ?? null, 'invoice_id' => $n['invoice_id'] ?? null,
            'invoice_number' => $numbers[$n['invoice_id'] ?? ''] ?? null, 'status' => (string) $n['status'], 'reason' => $n['reason_note'] ?? $n['reason'] ?? null,
            'issue_date' => $n['issue_date'] ?? null, 'due_date' => $n['due_date'] ?? null, 'total' => $money($n['total'] ?? null, $n),
            'amount_due' => $money($n['amount_due'] ?? null, $n), 'paid_at' => $n['paid_at'] ?? null, 'timezone' => $timezone], $notes);
    }

    public function debitNotePdf(BillingProfile $profile, string $id): string
    {
        return $this->cloudBill->download('debit-notes/'.$this->debitNote($profile, $id)['id'].'/pdf');
    }

    /** @return array{url: string, expires_at: string|null} CloudBill's hosted page to pay a debit note */
    public function debitNotePaymentLink(BillingProfile $profile, string $id): array
    {
        $note = $this->debitNote($profile, $id);
        if (($note['status'] ?? null) !== 'open' || bccomp(self::decimal($note['amount_due'] ?? null), '0', 2) <= 0) {
            throw new ConflictHttpException('Nothing is due on this debit note.');
        }
        $link = $this->cloudBill->post("debit-notes/{$note['id']}/payment-link", [], "pay-link:{$note['id']}:".now()->format('YmdH'))['data'] ?? [];

        return ['url' => (string) ($link['url'] ?? ''), 'expires_at' => is_string($link['expires_at'] ?? null) ? $link['expires_at'] : null];
    }

    /** @return array<string, mixed> a debit note of this account */
    private function debitNote(BillingProfile $profile, string $id): array
    {
        $note = $this->get("debit-notes/{$id}");

        return $this->visible($profile, $note) ? $note : throw new NotFoundHttpException;
    }

    /**
     * Open invoices and debit notes: how many and how much is due (one currency per account).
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
        foreach ($this->cloudBill->get('debit-notes', ['billing_account_id' => $this->account($profile), 'status' => 'open', 'limit' => 100])['data'] ?? [] as $n) {
            if (is_array($n) && ($n['billing_account_id'] ?? null) === $this->account($profile) && bccomp(self::decimal($n['amount_due'] ?? null), '0', 2) > 0) {
                $total = bcadd($total, self::decimal($n['amount_due']), 2);
                $open[] = $n;
            }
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
            'prepaid_settled' => $money('prepaid_settled_total'), 'promotional_credit' => $money('promotional_credit_total'), 'amount_paid' => $money('amount_paid'), 'amount_credited' => $money('amount_credited'), 'amount_due' => $money('amount_due'),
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
                'tax' => self::decimal($item['tax_amount'] ?? null), 'total' => self::decimal($item['total'] ?? null), 'taxes' => $lineTaxes,
                'resource' => is_array($item['resource'] ?? null) ? $item['resource'] : null];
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
