<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Billing\Application\Accruals;
use Modules\Billing\Application\Balance;
use Modules\Billing\Application\CostHistory;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\Payments;
use Modules\Billing\Application\Spend;
use Modules\Billing\Application\Terms;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Http\Requests\TaxCertificateRequest;
use Modules\Billing\Http\Requests\TaxWithholdingRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/** Billing overview and invoices. Seeing needs `billing.view`; paying needs `billing.manage`. */
final readonly class InvoiceController
{
    public function __construct(private Invoices $invoices, private Balance $balance, private Accruals $accruals, private Spend $spend) {}

    /** Balance or credit, prepaid charges since the last invoice, what is due, and the latest invoices. */
    public function overview(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $profile = $this->profile($organization);
        $prepaid = $profile->payment_model === 'prepaid';
        $spend = $this->spend->of($profile);
        $account = (string) $profile->cloudbill_billing_account_id;
        // The page's other parts, in this one request (one call to the portal, CloudBill's calls one after another). Each is
        // optional: one CloudBill can't answer now comes back null, and the page shows the rest.
        $optional = static function (callable $part): mixed {
            try {
                return $part();
            } catch (Throwable $exception) {
                report($exception);

                return null;
            }
        };
        $costs = $optional(fn (): array => app(CostHistory::class)->of($profile));
        $history = $prepaid ? $optional(fn (): array => app(Payments::class)->walletHistory($profile, null, 50)['data']) : null;

        return new JsonResponse(['data' => ['object' => 'billing_overview', 'balance' => $this->balance->of($profile),
            'accruing' => $prepaid ? $this->accruals->of($profile) : null,
            'unbilled' => $spend['total'],
            'due' => $this->invoices->due($profile), 'recent_invoices' => $this->invoices->list($profile, null, null, 5)['data'],
            // This month so far and last month (the cost history's last two), what each resource ran up, what renews.
            'months' => $costs === null ? null : ['timezone' => $costs['timezone'], 'this' => $costs['months'][count($costs['months']) - 1] ?? null, 'last' => $costs['months'][count($costs['months']) - 2] ?? null],
            'spend' => $spend,
            'terms' => $optional(fn (): array => app(Terms::class)->of($profile)),
            'budget' => $optional(fn (): mixed => $this->cloudBill()->get("billing-accounts/{$account}/budget")['data'] ?? null),
            'offers' => $optional(fn (): array => ['discounts' => array_values(array_filter($this->cloudBill()->get("billing-accounts/{$account}/discounts")['data'] ?? [], static fn ($d): bool => is_array($d) && ($d['status'] ?? null) === 'active')),
                'credits' => array_values(array_filter($this->cloudBill()->get("billing-accounts/{$account}/promotional-credits")['data'] ?? [], static fn ($c): bool => is_array($c) && ($c['status'] ?? null) === 'active'))]),
            'wallet_activity' => $history === null ? null : array_slice($history, 0, 6),
            'running' => $history === null ? null : self::running($history, $spend['currency'])]]);
    }

    /**
     * Prepaid: what running costs a day, from the wallet's hourly usage charges in the last 24 hours. The middle one of
     * them (median) times 24, so a fixed term charged on its first hour doesn't count as a day's running.
     *
     * @param  list<array<string, mixed>>  $history  the wallet's latest movements, newest first
     * @return array{hourly: array{amount: string, currency: string}, daily: array{amount: string, currency: string}, hours: int}|null
     */
    private static function running(array $history, string $currency): ?array
    {
        $since = now()->subDay();
        $charges = [];
        foreach ($history as $t) {
            $amount = is_array($t['amount'] ?? null) ? (string) ($t['amount']['amount'] ?? '0') : (string) ($t['amount'] ?? '0');
            if (($t['type'] ?? null) === 'charge' && is_string($t['occurred_at'] ?? null) && now()->parse($t['occurred_at'])->greaterThan($since) && is_numeric($amount)) {
                $charges[] = ltrim($amount, '-');
            }
        }
        if ($charges === []) {
            return null;
        }
        usort($charges, static fn (string $a, string $b): int => bccomp($a, $b, 4));
        $hourly = bcadd($charges[intdiv(count($charges), 2)], '0', 2);

        return ['hourly' => ['amount' => $hourly, 'currency' => $currency], 'daily' => ['amount' => bcmul($hourly, '24', 2), 'currency' => $currency], 'hours' => count($charges)];
    }

    private function cloudBill(): CloudBillClient
    {
        return app(CloudBillClient::class);
    }

    /** The last 12 months, before tax, by kind and project, from invoices; this month so far as an estimate. */
    public function costs(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => app(CostHistory::class)->of($this->profile($organization))]);
    }

    /** Fixed terms (monthly, yearly) by resource, soonest renewal first: what the term cost and the next one's price, before tax. */
    public function terms(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => app(Terms::class)->of($this->profile($organization))]);
    }

    /** Since the last invoice, before tax, per machine (with its IPv4 and licence), volume and network: CloudBill's estimate. */
    public function spend(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => ['object' => 'billing_spend', ...$this->spend->of($this->profile($organization))]]);
    }

    /** Newest first, 10 a page; `type` = tax (tax invoices) or statements (usage statements); `q`: part of the number; `status` = open, paid, void or uncollectible; `cursor` from `next_cursor`. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $request->validate(['status' => ['nullable', 'in:open,paid,void,uncollectible'], 'cursor' => ['nullable', 'string', 'max:512'], 'type' => ['nullable', 'in:tax,statements'], 'q' => ['nullable', 'string', 'max:64']]);
        $page = $this->invoices->list($this->profile($organization), $request->string('status')->toString() ?: null, $request->string('cursor')->toString() ?: null,
            type: $request->string('type')->toString() ?: null, search: $request->string('q')->trim()->toString() ?: null);

        return new JsonResponse(['data' => $page['data'], 'next_cursor' => $page['next_cursor']]);
    }

    public function show(Request $request, Organization $organization, string $invoice): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => $this->invoices->show($this->profile($organization), $invoice)]);
    }

    /** The invoice as a PDF (or one of its credit notes, `?credit_note=`). */
    public function pdf(Request $request, Organization $organization, string $invoice): Response
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $request->validate(['credit_note' => ['nullable', 'uuid']]);
        $note = $request->string('credit_note')->toString() ?: null;
        $pdf = $this->invoices->pdf($this->profile($organization), $invoice, $note);

        return new Response($pdf, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="'.($note === null ? 'invoice' : 'credit-note').'-'.substr($note ?? $invoice, 0, 8).'.pdf"']);
    }

    /**
     * Debit notes: extra charges added to an issued invoice, each payable by its own due date.
     *
     * @response array{data: list<array{id: string, number: string|null, invoice_id: string|null, invoice_number: string|null, status: string, reason: string|null, issue_date: string|null, due_date: string|null, total: array{amount: string, currency: string}, amount_due: array{amount: string, currency: string}, paid_at: string|null, timezone: string}>}
     */
    public function debitNotes(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => $this->invoices->debitNotes($this->profile($organization))]);
    }

    public function debitNotePdf(Request $request, Organization $organization, string $debitNote): Response
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new Response($this->invoices->debitNotePdf($this->profile($organization), $debitNote), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="debit-note-'.substr($debitNote, 0, 8).'.pdf"']);
    }

    /** A CloudBill hosted page to pay what is due on a debit note. */
    public function debitNotePaymentLink(Request $request, Organization $organization, string $debitNote): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);

        return new JsonResponse(['data' => ['object' => 'debit_note_payment_link', ...$this->invoices->debitNotePaymentLink($this->profile($organization), $debitNote)]], 201);
    }

    /** A CloudBill hosted page to pay what is due on an open invoice. */
    public function paymentLink(Request $request, Organization $organization, string $invoice): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);

        return new JsonResponse(['data' => ['object' => 'invoice_payment_link', ...$this->invoices->paymentLink($this->profile($organization), $invoice)]], 201);
    }

    /** TDS deducted when paying an open invoice (India, businesses): CloudBill counts it toward the invoice. */
    public function recordWithholding(TaxWithholdingRequest $request, Organization $organization, string $invoice): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        /** @var array{amount: string, section?: string|null, deducted_on?: string|null, note?: string|null} $input */
        $input = $request->validated();

        return new JsonResponse(['data' => $this->invoices->recordWithholding($this->profile($organization), $invoice, $input)], 201);
    }

    /** The Form 16A for a recorded TDS amount. */
    public function withholdingCertificate(TaxCertificateRequest $request, Organization $organization, string $taxWithholding): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);

        return new JsonResponse(['data' => $this->invoices->withholdingCertificate($this->profile($organization), $taxWithholding,
            $request->string('certificate_number')->trim()->toString(), $request->string('received_on')->toString())]);
    }

    private function profile(Organization $organization): BillingProfile
    {
        $profile = BillingProfile::for($organization);

        return $profile->isSetUp() ? $profile : throw new ConflictHttpException('Set up billing details first.');
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
