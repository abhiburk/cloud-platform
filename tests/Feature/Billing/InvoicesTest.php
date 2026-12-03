<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Application\Invoices;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* Billing overview and invoices (B1), read from a fake CloudBill. */

function cbInvoice(string $id, string $status, string $account = 'ba_1', array $extra = []): array
{
    return ['id' => $id, 'number' => 'INV/26-27/'.substr($id, -4), 'status' => $status, 'kind' => 'periodic', 'billing_account_id' => $account, 'currency' => 'INR',
        'period' => ['start' => '2026-11-01T00:00:00Z', 'end' => '2026-12-01T00:00:00Z'], 'issue_date' => '2026-12-01', 'due_date' => '2026-12-15', 'paid_at' => null,
        'subtotal' => '1000.00', 'discount_total' => '0.00', 'tax_total' => '180.00', 'total' => '1180.00', 'prepaid_settled_total' => '0.00', 'amount_paid' => '0.00',
        'amount_credited' => '0.00', 'amount_due' => $status === 'open' ? '1180.00' : '0.00', 'tax_status' => 'calculated', 'tax_notes' => [],
        'items' => [['description' => 'web-01: compute.vm.starter (hourly)', 'line_type' => 'usage', 'quantity' => '730', 'unit_amount' => '1.37', 'amount' => '1000.00',
            'discount_amount' => '0.00', 'tax_amount' => '180.00', 'total' => '1180.00', 'period' => null, 'taxes' => [
                ['tax_type' => 'gst', 'rate_name' => 'CGST 9%', 'rate' => '0.09', 'taxable_amount' => '1000.00', 'tax_amount' => '90.00'],
                ['tax_type' => 'gst', 'rate_name' => 'SGST 9%', 'rate' => '0.09', 'taxable_amount' => '1000.00', 'tax_amount' => '90.00']]]],
        'seller' => ['legal_name' => 'Jeev Cloud Pvt Ltd'], 'buyer' => ['legal_name' => 'Globex Technologies Pvt Ltd'], ...$extra];
}

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->sent = [];
    $this->invoices = [
        'inv_0003' => cbInvoice('00000000-0000-7000-8000-000000000003', 'open'),
        'inv_0002' => cbInvoice('00000000-0000-7000-8000-000000000002', 'draft'),
        'inv_0001' => cbInvoice('00000000-0000-7000-8000-000000000001', 'paid', extra: ['paid_at' => '2026-11-02T10:00:00Z']),
        // Another customer's: a filter CloudBill ignored must never leak it.
        'inv_9999' => cbInvoice('00000000-0000-7000-8000-000000009999', 'open', 'ba_other'),
    ];
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    Http::fake(function (Request $request) use ($money) {
        $this->sent[] = $request;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $byId = collect($this->invoices)->keyBy('id');

        $notes = collect($this->debitNotes ?? [])->keyBy('id');

        return match (true) {
            str_ends_with($path, '/api/v1/debit-notes') => Http::response(['data' => array_values(array_filter($this->debitNotes ?? [],
                fn (array $n) => ! isset($request['status']) || $n['status'] === $request['status'])), 'meta' => ['has_more' => false]]),
            preg_match('#/debit-notes/([0-9a-f-]{36})/pdf$#', $path) === 1 => Http::response('%PDF-1.7 debit note', 200, ['Content-Type' => 'application/pdf']),
            preg_match('#/debit-notes/([0-9a-f-]{36})/payment-link$#', $path, $m) === 1 => Http::response(['data' => ['url' => "https://cloud-bill.test/pay/{$m[1]}?kind=debit_note", 'expires_at' => null]], 201),
            preg_match('#/debit-notes/([0-9a-f-]{36})$#', $path, $m) === 1 => $notes->has($m[1]) ? Http::response(['data' => $notes[$m[1]]]) : Http::response(['code' => 'not_found'], 404),
            str_ends_with($path, '/api/v1/invoices') => Http::response(['data' => array_values(array_filter($this->invoices,
                fn (array $i) => ! isset($request['status']) || $i['status'] === $request['status'])), 'meta' => ['has_more' => false, 'next_cursor' => null]]),
            preg_match('#/invoices/([0-9a-f-]{36})/pdf$#', $path, $m) === 1 => Http::response('%PDF-1.7 invoice '.$m[1], 200, ['Content-Type' => 'application/pdf']),
            preg_match('#/credit-notes/([^/]+)/pdf$#', $path) === 1 => Http::response('%PDF-1.7 credit note', 200, ['Content-Type' => 'application/pdf']),
            preg_match('#/invoices/([0-9a-f-]{36})/payment-link$#', $path, $m) === 1 => Http::response(['data' => ['url' => "https://cloud-bill.test/pay/{$m[1]}", 'expires_at' => '2026-12-15T00:00:00Z']], 201),
            preg_match('#/invoices/([0-9a-f-]{36})$#', $path, $m) === 1 => $byId->has($m[1]) ? Http::response(['data' => $byId[$m[1]]]) : Http::response(['code' => 'not_found'], 404),
            str_ends_with($path, '/tax-withholdings') && $request->method() === 'GET' => Http::response(['data' => $this->withholdings ?? []]),
            preg_match('#/invoices/([0-9a-f-]{36})/tax-withholdings$#', $path, $m) === 1 => (function () use ($request, $m) {
                $w = ['id' => '00000000-0000-7000-8000-0000000000d1', 'billing_account_id' => 'ba_1', 'invoice_id' => $m[1], 'amount' => ['amount' => $request['amount'], 'currency' => 'INR'],
                    'section' => $request['section'] ?? null, 'deducted_on' => $request['deducted_on'] ?? '2026-12-02', 'status' => 'claimed', 'certificate_number' => null, 'certificate_received_on' => null, 'note' => null];
                $this->withholdings = [...($this->withholdings ?? []), $w];

                return Http::response(['data' => $w], 201);
            })(),
            preg_match('#/tax-withholdings/([0-9a-f-]{36})/certificate$#', $path) === 1 => Http::response(['data' => [...($this->withholdings[0] ?? []), 'status' => 'certificate_received',
                'certificate_number' => $request['certificate_number']]]),
            str_ends_with($path, '/credit-notes/cn_1') => Http::response(['data' => ['id' => 'cn_1', 'invoice_id' => '00000000-0000-7000-8000-000000000003', 'billing_account_id' => 'ba_1']]),
            str_ends_with($path, '/credit-notes') => Http::response(['data' => [['id' => 'cn_1', 'number' => 'CN/26-27/0001', 'reason' => 'usage_correction', 'total' => '118.00', 'billing_account_id' => 'ba_1'],
                ['id' => 'cn_x', 'number' => 'CN-OTHER', 'billing_account_id' => 'ba_other']]]),
            str_ends_with($path, '/prepaid-accruals') => Http::response(['data' => [['billing_account_id' => 'ba_1', 'estimated' => $money('412.30'), 'charged' => $money('400.00')],
                ['billing_account_id' => 'ba_1', 'estimated' => $money('87.70'), 'charged' => $money('87.70')]]]),
            str_ends_with($path, '/billing-accounts/ba_1/unbilled-charges') => Http::response(['data' => ['currency' => 'INR', 'as_of' => '2026-12-01T11:00:00Z',
                'total' => $money('9.46'), 'other' => $money('0.50'), 'resources' => [
                    ['external_resource_type' => 'compute.instance', 'external_resource_id' => 'vm_1', 'display_name' => 'web-01', 'amount' => $money('6.00')],
                    ['external_resource_type' => 'network.ip_address', 'external_resource_id' => 'vm_1', 'display_name' => 'web-01 public IPv4', 'amount' => $money('1.64')],
                    ['external_resource_type' => 'storage.volume', 'external_resource_id' => 'vol_1', 'display_name' => 'web-01-data (50 GB)', 'amount' => $money('1.10')],
                    ['external_resource_type' => 'network.network', 'external_resource_id' => 'net_1', 'display_name' => 'Network default', 'amount' => $money('0.22')]]]]),
            str_ends_with($path, '/billing-accounts/ba_1/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'over_limit' => false,
                'wallet' => ['cash' => $money('2000.00'), 'reserved' => $money('0.00'), 'available' => $money('2000.00')]]]),
            // The wallet's hourly usage charges (one a fixed term made larger) and a top-up, newest first.
            str_ends_with($path, '/billing-accounts/ba_1/wallet/transactions') => Http::response(['data' => array_map(fn (array $t) => [...$t, 'occurred_at' => now()->subHours($t['h'])->toIso8601ZuluString()], [
                ['id' => 't1', 'type' => 'charge', 'amount' => '-25.60', 'h' => 1], ['id' => 't2', 'type' => 'charge', 'amount' => '-593.75', 'h' => 2],
                ['id' => 't3', 'type' => 'charge', 'amount' => '-25.45', 'h' => 3], ['id' => 't4', 'type' => 'top_up', 'amount' => '5000.00', 'h' => 4],
                ['id' => 't5', 'type' => 'charge', 'amount' => '-25.84', 'h' => 30]])]),
            str_ends_with($path, '/billing-accounts/ba_1/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => []]]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['countries' => [], 'payment_models' => ['prepaid']]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->json('data.id');
    BillingProfile::for(Organization::query()->findOrFail($this->org))->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1',
        'currency' => 'INR', 'payment_model' => 'prepaid'])->save();
    $this->base = "/api/v1/organizations/{$this->org}";
});

it('lists the account\'s invoices newest first, never drafts or another account\'s', function (): void {
    $list = $this->getJson("{$this->base}/invoices")->assertOk()->json('data');
    expect(array_column($list, 'id'))->toBe(['00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000001'])
        ->and($list[0]['amount_due'])->toBe(['amount' => '1180.00', 'currency' => 'INR']);
    $call = collect($this->sent)->first(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/invoices'));
    expect($call['billing_account_id'])->toBe('ba_1')->and($call['sort'])->toBe('-id');
    $this->getJson("{$this->base}/invoices?status=open")->assertJsonCount(1, 'data');
    $this->getJson("{$this->base}/invoices?status=draft")->assertUnprocessable();

    // Tax invoices and usage statements are listed apart (CloudBill's `kind`).
    $this->getJson("{$this->base}/invoices?type=statements")->assertOk();
    $kinds = collect($this->sent)->filter(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/invoices'))->map(fn (Request $r) => $r->data()['kind'] ?? null)->values()->all();
    expect($kinds[0])->toBeNull()->and(end($kinds))->toBe('statement');
    $this->getJson("{$this->base}/invoices?type=tax")->assertOk();
    $last = collect($this->sent)->filter(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/invoices'))->last();
    expect($last->data()['kind'])->toBe('periodic,prepayment,installment');
    $this->getJson("{$this->base}/invoices?type=receipts")->assertUnprocessable();

    // Searching by number is CloudBill's (`q`).
    $this->getJson("{$this->base}/invoices?q=%2000015%20")->assertOk();
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/invoices'))->last()->data()['q'])->toBe('00015');
});

it('shows one invoice with its lines, a tax summary and credit notes; others\' and drafts are not found', function (): void {
    $invoice = $this->getJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000003")->assertOk()->json('data');
    expect($invoice['lines'][0])->toMatchArray(['description' => 'web-01: compute.vm.starter (hourly)', 'amount' => '1000.00', 'total' => '1180.00'])
        ->and($invoice['taxes'])->toBe([['name' => 'CGST 9%', 'taxable' => '1000.00', 'amount' => '90.00'], ['name' => 'SGST 9%', 'taxable' => '1000.00', 'amount' => '90.00']])
        ->and($invoice['credit_notes'])->toHaveCount(1)->and($invoice['credit_notes'][0]['number'])->toBe('CN/26-27/0001');
    $this->getJson("{$this->base}/invoices/00000000-0000-7000-8000-000000009999")->assertNotFound();   // another account's
    $this->getJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000002")->assertNotFound();   // draft
    $this->getJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000404")->assertNotFound();
    $this->get("{$this->base}/invoices/00000000-0000-7000-8000-000000009999/pdf")->assertNotFound();
});

it('downloads the PDF and opens a pay link only for what is due', function (): void {
    $pdf = $this->get("{$this->base}/invoices/00000000-0000-7000-8000-000000000003/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF');
    $this->get("{$this->base}/invoices/00000000-0000-7000-8000-000000000003/pdf?credit_note=00000000-0000-7000-8000-00000000cccc")->assertNotFound();

    $this->postJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000003/payment-link")->assertCreated()
        ->assertJsonPath('data.url', 'https://cloud-bill.test/pay/00000000-0000-7000-8000-000000000003');
    expect(collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/payment-link'))->header('Idempotency-Key')[0])->toStartWith('pay-link:');
    $this->postJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000001/payment-link")->assertConflict();   // paid
});

it('sums the overview from CloudBill: balance, prepaid charges so far and what is due', function (): void {
    $data = $this->getJson("{$this->base}/billing/overview")->assertOk()->json('data');
    expect($data['accruing'])->toBe(['estimated' => ['amount' => '500.00', 'currency' => 'INR'], 'charged' => ['amount' => '487.70', 'currency' => 'INR']])
        ->and($data['due'])->toBe(['count' => 1, 'amount' => ['amount' => '1180.00', 'currency' => 'INR']])
        ->and($data['recent_invoices'])->toHaveCount(2)->and($data['balance']['wallet']['available']['amount'])->toBe('2000.00')
        // Running cost: the median of the last 24 hours' hourly charges (25.45, 25.60, 593.75), not their average; the 30-hour-old one is out.
        ->and($data['running'])->toBe(['hourly' => ['amount' => '25.60', 'currency' => 'INR'], 'daily' => ['amount' => '614.40', 'currency' => 'INR'], 'hours' => 3])
        ->and($data['wallet_activity'])->toHaveCount(5)->and($data['spend']['total']['amount'])->toBe('9.46');
});

it('keeps billing to members with billing access; paying needs billing.manage', function (): void {
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("{$this->base}/invoices")->assertForbidden();
    $this->actingAs($member)->getJson("{$this->base}/billing/overview")->assertForbidden();
    $this->actingAs($member)->get("{$this->base}/invoices/00000000-0000-7000-8000-000000000003/pdf")->assertForbidden();

    $stranger = User::factory()->create()->fresh();
    $this->actingAs($stranger)->getJson("{$this->base}/invoices")->assertStatus(404);
});

it('groups spend since the last invoice per machine (with its IPv4), volume and network, largest first', function (): void {
    $spend = $this->getJson("{$this->base}/billing/spend")->assertOk()->json('data');
    expect($spend['total'])->toBe(['amount' => '9.46', 'currency' => 'INR'])
        ->and(array_column($spend['resources'], 'kind'))->toBe(['machine', 'volume', 'network'])
        ->and($spend['resources'][0])->toMatchArray(['id' => 'vm_1', 'name' => 'web-01', 'amount' => ['amount' => '7.64', 'currency' => 'INR']])
        ->and($spend['resources'][0]['parts'])->toBe([['part' => 'machine', 'amount' => '6.00'], ['part' => 'public_ipv4', 'amount' => '1.64']]);
    $this->getJson("{$this->base}/billing/overview")->assertJsonPath('data.unbilled.amount', '9.46');
});

it('groups an invoice\'s lines by resource and project, with the portal\'s own names; lines of no resource under other', function (): void {
    $project = DB::table('projects')->where('organization_id', $this->org)->value('id');
    $volume = (string) Str::uuid();
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    DB::table('volumes')->insert(['id' => $volume, 'organization_id' => $this->org, 'project_id' => $project, 'name' => 'db-data', 'region_id' => DB::table('catalog_regions')->value('id'),
        'size_gb' => 50, 'billing_cycle' => 'hourly', 'price_reference' => '{}', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    $line = fn (string $description, string $amount, ?array $resource) => ['description' => $description, 'line_type' => 'usage', 'quantity' => '1', 'unit_amount' => $amount,
        'amount' => $amount, 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total' => $amount, 'period' => null, 'taxes' => [], 'resource' => $resource];
    $this->invoices['inv_0003']['items'] = [
        $line('gone-vm: compute.hours', '300.00', ['type' => 'compute.instance', 'external_id' => 'vm_old', 'name' => 'gone-vm']),
        $line('db-data (50 GB)', '40.00', ['type' => 'storage.volume', 'external_id' => $volume, 'name' => 'db-data (50 GB)']),
        $line('gone-vm public IPv4', '25.00', ['type' => 'network.ip_address', 'external_id' => 'vm_old', 'name' => 'gone-vm public IPv4']),
        $line('Adjustment', '5.00', null),
    ];

    $invoice = $this->getJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000003")->assertOk()->json('data');
    expect(array_map(fn (array $g) => [$g['kind'], $g['name'], $g['project']['name'] ?? null, $g['total'], $g['lines']], $invoice['groups']))->toBe([
        ['volume', 'db-data', 'Default', '40.00', [1]],              // in a project the portal knows: its own name
        ['machine', 'gone-vm', null, '325.00', [0, 2]],             // a machine (with its IPv4) the portal no longer has: CloudBill's name
        ['other', null, null, '5.00', [3]],
    ])->and(array_column($invoice['lines'], 'part'))->toBe(['machine', 'volume', 'public_ipv4', null]);
});

it('records TDS on an open invoice of an Indian business, never more than is due, and its Form 16A', function (): void {
    BillingProfile::query()->where('organization_id', $this->org)->update(['country_code' => 'IN', 'customer_type' => 'business']);
    $invoice = "{$this->base}/invoices/00000000-0000-7000-8000-000000000003";
    $this->getJson($invoice)->assertJsonPath('data.tds_available', true)->assertJsonPath('data.tax_withholdings', []);

    $this->postJson("{$invoice}/tax-withholdings", ['amount' => '2000.00'])->assertConflict();   // more than the 1,180.00 due
    $this->postJson("{$invoice}/tax-withholdings", ['amount' => '20', 'deducted_on' => '2099-01-01'])->assertUnprocessable()->assertJsonValidationErrors('deducted_on');
    $this->postJson("{$invoice}/tax-withholdings", ['amount' => '20.00', 'section' => '194J', 'deducted_on' => '2026-12-01'])->assertCreated()->assertJsonPath('data.status', 'claimed');
    $sent = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/tax-withholdings') && $r->method() === 'POST');
    expect($sent->data())->toBe(['amount' => '20.00', 'section' => '194J', 'deducted_on' => '2026-12-01'])->and($sent->hasHeader('Idempotency-Key'))->toBeTrue();
    $this->getJson($invoice)->assertJsonPath('data.tax_withholdings.0.amount.amount', '20.00');

    $this->postJson("{$this->base}/tax-withholdings/00000000-0000-7000-8000-0000000000d1/certificate", ['certificate_number' => 'ABCD1234X', 'received_on' => '2026-12-02'])
        ->assertOk()->assertJsonPath('data.status', 'certificate_received');
    $this->postJson("{$this->base}/tax-withholdings/00000000-0000-7000-8000-0000000000ff/certificate", ['certificate_number' => 'X', 'received_on' => '2026-12-02'])->assertNotFound();
    // Paid invoices take none.
    $this->postJson("{$this->base}/invoices/00000000-0000-7000-8000-000000000001/tax-withholdings", ['amount' => '10.00'])->assertConflict();
});

it('sums costs per month by kind and project from invoices (never top-ups), with this month so far as an estimate', function (): void {
    $this->travelTo('2026-12-15T10:00:00Z');
    $project = DB::table('projects')->where('organization_id', $this->org)->value('id');
    $volume = (string) Str::uuid();
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    DB::table('volumes')->insert(['id' => $volume, 'organization_id' => $this->org, 'project_id' => $project, 'name' => 'db-data', 'region_id' => DB::table('catalog_regions')->value('id'),
        'size_gb' => 50, 'billing_cycle' => 'hourly', 'price_reference' => '{}', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
    $line = fn (string $amount, ?array $resource, string $discount = '0.00') => ['description' => 'x', 'line_type' => 'usage', 'quantity' => '1', 'unit_amount' => $amount,
        'amount' => $amount, 'discount_amount' => $discount, 'tax_amount' => '0.00', 'total' => $amount, 'period' => null, 'taxes' => [], 'resource' => $resource];
    $this->invoices['inv_0003']['items'] = [
        $line('300.00', ['type' => 'compute.instance', 'external_id' => 'vm_old', 'name' => 'gone-vm'], '50.00'),
        $line('25.00', ['type' => 'network.ip_address', 'external_id' => 'vm_old', 'name' => 'gone-vm public IPv4']),
        $line('40.00', ['type' => 'storage.volume', 'external_id' => $volume, 'name' => 'db-data']),
        $line('100.00', ['type' => 'license.os', 'external_id' => 'vm_old', 'name' => 'gone-vm licence']),
    ];
    $this->invoices['inv_0001']['kind'] = 'prepayment';   // a top-up: never a cost

    $months = collect($this->getJson("{$this->base}/billing/costs")->assertOk()->json('data.months'))->keyBy('month');
    expect($months)->toHaveCount(12)->and($months->keys()->first())->toBe('2026-01')
        ->and($months['2026-11']['total'])->toBe('415.00')
        ->and($months['2026-11']['kinds'])->toBe(['compute' => '250.00', 'storage' => '40.00', 'network' => '25.00', 'licences' => '100.00', 'services' => '0.00', 'other' => '0.00'])
        ->and(array_map(fn ($p) => [$p['name'], $p['amount']], $months['2026-11']['projects']))->toBe([[null, '375.00'], ['Default', '40.00']])
        ->and($months['2026-12']['estimate'])->toBeTrue()->and($months['2026-12']['kinds']['compute'])->toBe('6.00')
        ->and($months['2026-12']['kinds']['network'])->toBe('1.86')->and($months['2026-10']['total'])->toBe('0.00');
});

it('lists debit notes, counts what they leave due, and opens a pay link only for an open one of this account', function (): void {
    $note = fn (string $id, string $status, string $account = 'ba_1') => ['id' => $id, 'number' => 'DN/26-27/'.substr($id, -4), 'status' => $status, 'invoice_id' => '00000000-0000-7000-8000-000000000001',
        'billing_account_id' => $account, 'currency' => 'INR', 'reason' => 'undercharge', 'reason_note' => 'Bandwidth over the plan', 'total' => '118.00',
        'amount_due' => $status === 'open' ? '118.00' : '0.00', 'issue_date' => '2026-12-02', 'due_date' => '2026-12-09', 'paid_at' => null];
    $this->debitNotes = [$note('00000000-0000-7000-8000-0000000000a1', 'open'), $note('00000000-0000-7000-8000-0000000000a2', 'paid'),
        $note('00000000-0000-7000-8000-0000000000a9', 'open', 'ba_other')];

    $rows = $this->getJson("/api/v1/organizations/{$this->org}/debit-notes")->assertOk()->json('data');
    expect(array_column($rows, 'number'))->toBe(['DN/26-27/00a1', 'DN/26-27/00a2'])      // never another account's
        ->and($rows[0])->toMatchArray(['invoice_number' => 'INV/26-27/0001', 'reason' => 'Bandwidth over the plan', 'amount_due' => ['amount' => '118.00', 'currency' => 'INR']]);
    expect(app(Invoices::class)->due(BillingProfile::query()->where('organization_id', $this->org)->sole()))
        ->toBe(['count' => 2, 'amount' => ['amount' => '1298.00', 'currency' => 'INR']]);   // the open invoice and the open debit note

    $this->postJson("/api/v1/organizations/{$this->org}/debit-notes/00000000-0000-7000-8000-0000000000a1/payment-link")->assertCreated()
        ->assertJsonPath('data.url', 'https://cloud-bill.test/pay/00000000-0000-7000-8000-0000000000a1?kind=debit_note');
    $this->postJson("/api/v1/organizations/{$this->org}/debit-notes/00000000-0000-7000-8000-0000000000a2/payment-link")->assertStatus(409);
    $this->postJson("/api/v1/organizations/{$this->org}/debit-notes/00000000-0000-7000-8000-0000000000a9/payment-link")->assertNotFound();
    $this->get("/api/v1/organizations/{$this->org}/debit-notes/00000000-0000-7000-8000-0000000000a1/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/api/v1/organizations/{$this->org}/debit-notes/00000000-0000-7000-8000-0000000000a9/pdf")->assertNotFound();
});
