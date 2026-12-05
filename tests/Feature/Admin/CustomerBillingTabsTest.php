<?php

declare(strict_types=1);

use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Widgets\OrganizationBillingTable;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Application\OrganizationService;

/* An organization's billing from CloudBill on its admin page (docs/ADMIN_PLAN.md §7.4). */

it('shows the organization\'s invoices and this month\'s spend from CloudBill, and says when it can\'t', function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    $down = false;
    $stubs = [
        '*/billing-accounts/ba_1/unbilled-charges' => Http::response(['data' => ['currency' => 'INR', 'total' => ['amount' => '412.50', 'currency' => 'INR'], 'other' => ['amount' => '0.00', 'currency' => 'INR'],
            'resources' => [['external_resource_type' => 'compute.instance', 'external_resource_id' => 'vm-1', 'display_name' => 'web-01', 'amount' => ['amount' => '412.50', 'currency' => 'INR']]]]]),
        '*/billing-accounts/ba_1' => Http::response(['data' => ['timezone' => 'Asia/Kolkata']]),
        // Its one price book (CloudBill ADR-0065).
        '*/pricing/customers/cus_1/price-book' => Http::response(['data' => ['source' => 'assigned', 'price_book' => ['code' => 'enterprise', 'name' => 'Enterprise', 'is_default' => false]]]),
        '*/invoices*' => Http::response(['data' => [
            ['id' => 'inv_1', 'number' => 'INV-0042', 'status' => 'open', 'kind' => 'periodic', 'currency' => 'INR', 'billing_account_id' => 'ba_1', 'issue_date' => '2026-12-01', 'total' => '1180.00', 'amount_due' => '1180.00'],
            ['id' => 'inv_2', 'number' => null, 'status' => 'draft', 'kind' => 'periodic', 'currency' => 'INR', 'billing_account_id' => 'ba_1', 'total' => '10.00'],
        ], 'meta' => ['has_more' => false]]),
    ];
    Http::fake(function ($request) use (&$down, $stubs) {
        if ($down) {
            return Http::response(['code' => 'unavailable'], 503);
        }
        foreach ($stubs as $pattern => $response) {
            if (Str::is($pattern, $request->url())) {
                return $response;
            }
        }

        return Http::response(['code' => 'not_found'], 404);
    });
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-360@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $org = app(OrganizationService::class)->create(User::factory()->create()->fresh(), 'Globex');
    Livewire::test(OrganizationBillingTable::class, ['scope' => 'organization.invoices', 'ownerId' => $org->id])->assertSee('Billing is not set up');

    BillingProfile::for($org)->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'currency' => 'INR'])->save();
    Livewire::test(OrganizationBillingTable::class, ['scope' => 'organization.invoices', 'ownerId' => $org->id])
        ->assertSee('INV-0042')->assertSee('1,180.00')->assertDontSee('10.00');   // drafts are not the customer's yet
    Livewire::test(OrganizationBillingTable::class, ['scope' => 'organization.spend', 'ownerId' => $org->id])->assertSee('web-01')->assertSee('412.50');
    Livewire::test(ViewOrganization::class, ['record' => $org->id])->assertOk()->assertSee('This month')->assertSee('Invoices')->assertSee('Price book')->assertSee('Enterprise');

    $down = true;
    cache()->flush();
    Livewire::test(OrganizationBillingTable::class, ['scope' => 'organization.spend', 'ownerId' => $org->id])->assertSee('CloudBill could not be reached');
});
