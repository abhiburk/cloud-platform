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
use Modules\Billing\Application\Spend;
use Modules\Billing\Application\Terms;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Http\Requests\TaxCertificateRequest;
use Modules\Billing\Http\Requests\TaxWithholdingRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Billing overview and invoices. Seeing needs `billing.view`; paying needs `billing.manage`. */
final readonly class InvoiceController
{
    public function __construct(private Invoices $invoices, private Balance $balance, private Accruals $accruals, private Spend $spend) {}

    /** Balance or credit, prepaid charges since the last invoice, what is due, and the latest invoices. */
    public function overview(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $profile = $this->profile($organization);

        return new JsonResponse(['data' => ['object' => 'billing_overview', 'balance' => $this->balance->of($profile),
            'accruing' => $profile->payment_model === 'prepaid' ? $this->accruals->of($profile) : null,
            'unbilled' => $this->spend->of($profile)['total'],
            'due' => $this->invoices->due($profile), 'recent_invoices' => $this->invoices->list($profile, null, null, 5)['data']]]);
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
