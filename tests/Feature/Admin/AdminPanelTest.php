<?php

declare(strict_types=1);

use App\Filament\Pages\Branding;
use App\Filament\Resources\Catalog\Pages\ManageRegions;
use App\Filament\Resources\LegalDocuments\Pages\ListLegalDocuments;
use App\Filament\Resources\Marketplace\Pages\ListApps;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Quotas\Pages\ManageQuotaRequests;
use App\Filament\Resources\Quotas\Pages\ManageQuotaTiers;
use App\Filament\Resources\Quotas\QuotaRequestResource;
use App\Filament\Support\CloudBillLinks;
use App\Filament\Widgets\BillingCard;
use App\Filament\Widgets\KpiOverview;
use App\Filament\Widgets\NeedsAttention;
use App\Filament\Widgets\ReadyToSell;
use App\Filament\Widgets\RegionsCard;
use App\Filament\Widgets\RelatedRecordsTable;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\CloudBillEvent;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Billing\Notifications\IdentityCheckReviewed;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Marketplace\Domain\App;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Organizations\Application\OrganizationService;
use Modules\Quotas\Application\QuotaRequests;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaTier;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalDocument;

/* The admin panel is for staff only: its own guard and accounts, MFA when required. */

it('lets active staff in and keeps portal users and inactive staff out', function (): void {
    $this->get('/admin')->assertRedirect('/admin/login');

    $this->actingAs(User::factory()->create())->get('/admin')->assertRedirect('/admin/login');

    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff')->get('/admin')->assertOk()->assertSee('Jeev Cloud admin')->assertSee('cp-trigger', false)->assertSee('command-palette', false)->assertDontSee('data-search-item', false)->assertDontSee('fi-global-search-field', false);   // the top bar's search button and its modal

    $staff->forceFill(['is_active' => false])->save();
    $this->actingAs($staff->refresh(), 'staff')->get('/admin')->assertForbidden();
});

it('requires authenticator-app MFA whenever the platform setting says so', function (): void {
    $panel = filament()->getPanel('admin');

    config(['platform.admin.mfa_required' => true]);
    expect($panel->isMultiFactorAuthenticationRequired())->toBeTrue();
    config(['platform.admin.mfa_required' => false]);
    expect($panel->isMultiFactorAuthenticationRequired())->toBeFalse();
});

it('creates staff with a one-time password and deactivates them', function (): void {
    $this->artisan('platform:staff', ['email' => 'Priya@Jeev.cloud', '--name' => 'Priya'])->assertSuccessful();
    expect(Staff::query()->sole()->only(['email', 'name', 'is_active']))->toBe(['email' => 'priya@jeev.cloud', 'name' => 'Priya', 'is_active' => true]);

    $this->artisan('platform:staff', ['email' => 'priya@jeev.cloud', '--deactivate' => true])->assertSuccessful();
    expect(Staff::query()->sole()->is_active)->toBeFalse();
});

it('lets staff edit branding and manage legal documents, keeping published versions unchanged', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff');

    $this->get('/admin/branding')->assertOk()->assertSee('Sign-in panel');
    Livewire::test(Branding::class)
        ->fillForm(['headline' => 'Servers in Frankfurt, billed by the hour.', 'highlights' => ['EU data residency']])
        ->call('save')->assertHasNoFormErrors();
    expect(Brand::current()->headline)->toBe('Servers in Frankfurt, billed by the hour.');

    $this->get('/admin/legal-documents')->assertOk();
    Livewire::test(ListLegalDocuments::class)
        ->callAction('create', data: ['kind' => 'terms', 'title' => 'Terms of service', 'version' => '2026-12', 'effective_at' => now()->subMinute(), 'source' => 'written', 'content' => '<p>Our terms</p>'])
        ->assertHasNoActionErrors();
    $document = LegalDocument::query()->sole();
    expect($document->external_url)->toBeNull()->and($document->isPublished())->toBeFalse();

    Livewire::test(ListLegalDocuments::class)->callTableAction('publish', $document);
    expect($document->refresh()->isPublished())->toBeTrue();
    Livewire::test(ListLegalDocuments::class)->assertTableActionHidden('edit', $document);   // published versions never change
});

it('shows organizations with their CloudBill status, members and the webhook inbox, without creating billing profiles', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops2@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create(['name' => 'Priya Shah'])->fresh();
    $ready = app(OrganizationService::class)->create($owner, 'Globex Technologies');
    $fresh = app(OrganizationService::class)->create($owner, 'Initech');
    BillingProfile::for($ready)->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'payment_model' => 'prepaid', 'ready_for_service' => true])->save();
    CloudBillEvent::query()->create(['id' => 'evt_1', 'type' => 'billing_account.readiness_changed', 'payload' => ['ready' => true], 'received_at' => now(), 'processed_at' => now()]);
    $this->actingAs($staff, 'staff');

    $this->get('/admin/organizations')->assertOk()->assertSee('Globex Technologies')->assertSee('Initech')->assertSee('Ready')->assertSee('Not set up');
    $this->get("/admin/organizations/{$ready->id}")->assertOk()->assertSee('ba_1')->assertSee('Prepaid wallet');
    Livewire::test(RelatedRecordsTable::class, ['scope' => 'organization.members', 'ownerId' => $ready->id])->assertSee('Priya Shah');
    Livewire::test(ListOrganizations::class)
        ->filterTable('ready_for_service', true)->assertCanSeeTableRecords([$ready])->assertCanNotSeeTableRecords([$fresh])
        ->resetTableFilters()->filterTable('ready_for_service', false)->assertCanSeeTableRecords([$fresh])->assertCanNotSeeTableRecords([$ready]);
    $this->get("/admin/organizations/{$fresh->id}")->assertOk();
    expect(BillingProfile::query()->where('organization_id', $fresh->id)->exists())->toBeFalse();

    $this->get('/admin/cloud-bill-events')->assertOk()->assertSee('billing_account.readiness_changed');
});

it('lets staff approve or reject an identity check under review from the organization page', function (): void {
    Notification::fake();
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    Http::fake([
        '*/customers/cus_1/verification' => Http::response(['data' => ['id' => 'cus_1']]),
        '*/readiness' => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => false, 'reason' => 'awaiting_verification', 'version' => 2]]),
    ]);
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops3@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    BillingProfile::for($org)->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'readiness_reason' => 'awaiting_verification'])->save();
    $check = KycCheck::query()->create(['organization_id' => $org->id, 'requested_by' => $owner->id, 'provider' => 'simulated', 'method' => 'pan', 'status' => 'pending', 'provider_reference' => 'sim_1']);
    $this->actingAs($staff, 'staff');

    Livewire::test(ListOrganizations::class)
        ->filterTable('identity_review')->assertCanSeeTableRecords([$org]);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->assertActionVisible('approveIdentity')
        ->callAction('rejectIdentity', data: ['note' => ''])->assertHasActionErrors(['note' => 'required']);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->callAction('rejectIdentity', data: ['note' => 'Name on PAN does not match.'])->assertHasNoActionErrors();

    expect($check->refresh()->status)->toBe('rejected')->and($check->note)->toBe('Name on PAN does not match.')->and($check->reviewed_by)->toBe($staff->id);
    Notification::assertSentTo($owner, IdentityCheckReviewed::class);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])->assertActionHidden('approveIdentity');
});

it('lets staff change an organization\'s machine limits', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops4@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $org = app(OrganizationService::class)->create(User::factory()->create()->fresh(), 'Globex');
    $this->actingAs($staff, 'staff');

    $quotas = app(Quotas::class);
    expect($quotas->tier($org->id)->code)->toBe('starter')->and($quotas->limit($org->id, 'compute.machines'))->toBe(3);   // new organizations start on Starter
    $business = QuotaTier::query()->where('code', 'business')->sole();
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->callAction('limits', data: ['tier' => $business->id, 'overrides' => [['resource' => 'compute.vcpus', 'region_id' => null, 'limit' => 64, 'note' => 'Agreed on a call']]])
        ->assertHasNoActionErrors();
    expect($quotas->tier($org->id)->code)->toBe('business')->and($quotas->limit($org->id, 'compute.machines'))->toBe(50)->and($quotas->limit($org->id, 'compute.vcpus'))->toBe(64)
        ->and($quotas->limits($org->id)['compute.vcpus']['']['source'])->toBe('override');
    Livewire::test(ViewOrganization::class, ['record' => $org->id])->assertSee('vCPUs: 0 of 64 (own limit)');
});

it('lets staff set a region\'s country (stored upper case) and shows the image list with icons', function (): void {
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $region = Region::query()->firstOrFail();

    Livewire::test(ManageRegions::class)
        ->callTableAction('edit', $region, ['name' => $region->name, 'country_code' => 'in'])->assertHasNoTableActionErrors();
    expect($region->refresh()->country_code)->toBe('IN');
    Livewire::test(ManageRegions::class)
        ->callTableAction('edit', $region, ['name' => $region->name, 'country_code' => 'IND'])->assertHasTableActionErrors(['country_code']);

    $this->get('/admin/catalog/images')->assertOk();
});

it('shows an organization\'s enforcement and lets staff carry out or decline a termination', function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    Http::fake(['*/acknowledge' => Http::response(['data' => []]), '*' => Http::response(['data' => []])]);
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops5@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $org = app(OrganizationService::class)->create(User::factory()->create()->fresh(), 'Globex');
    BillingProfile::for($org)->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'suspended_at' => now(), 'terminate_requested_at' => now(),
        'enforcement_reason' => 'invoice_overdue'])->save();
    EnforcementDirective::query()->create(['id' => $id = (string) Str::uuid(), 'organization_id' => $org->id, 'action' => 'terminate',
        'reason' => 'invoice_overdue', 'status' => 'awaiting_staff', 'message' => 'Every machine is stopped; deleting waits for staff.', 'received_at' => now()]);
    $this->actingAs($staff, 'staff');

    Livewire::test(ListOrganizations::class)->filterTable('termination_waiting')->assertCanSeeTableRecords([$org]);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->assertSee('Termination requested')->assertSee('invoice_overdue')->assertSee('deleting waits for staff')
        ->assertActionVisible('terminate')->assertActionVisible('keepOrganization')
        ->callAction('terminate', data: ['confirm' => 'Globe'])->assertHasActionErrors(['confirm']);
    expect(EnforcementDirective::query()->findOrFail($id)->status)->toBe('awaiting_staff');   // a wrong name deletes nothing

    Livewire::test(ViewOrganization::class, ['record' => $org->id])->callAction('keepOrganization', data: ['note' => 'Paid today.'])->assertHasNoActionErrors();
    expect(EnforcementDirective::query()->findOrFail($id)->status)->toBe('rejected')
        ->and(BillingProfile::for($org)->terminate_requested_at)->toBeNull();
    Livewire::test(ViewOrganization::class, ['record' => $org->id])->assertActionHidden('terminate');
});

it('lets staff edit quota tiers and decide limit requests', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops6@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $this->actingAs($staff, 'staff');

    Livewire::test(ManageQuotaTiers::class)
        ->callAction('create', data: ['name' => 'Partner', 'code' => 'partner', 'is_default' => true, 'sort' => 4,
            'limits' => [['resource' => 'compute.machines', 'region_id' => null, 'limit' => 200], ['resource' => 'compute.machines', 'region_id' => null, 'limit' => 300]]])
        ->assertHasActionErrors();     // a resource twice for the same region
    Livewire::test(ManageQuotaTiers::class)
        ->callAction('create', data: ['name' => 'Partner', 'code' => 'partner', 'is_default' => true, 'sort' => 4, 'limits' => [['resource' => 'compute.machines', 'region_id' => null, 'limit' => 200]]])
        ->assertHasNoActionErrors();
    $partner = QuotaTier::query()->where('code', 'partner')->sole();
    expect($partner->limits()->pluck('limit', 'resource')->all())->toBe(['compute.machines' => 200])
        ->and(QuotaTier::query()->where('is_default', true)->pluck('code')->all())->toBe(['partner']);

    $request = app(QuotaRequests::class)->request($org, $owner, 'compute.vcpus', null, 40, 'A database cluster next month.');
    Livewire::test(ManageQuotaRequests::class)
        ->assertCanSeeTableRecords([$request])
        ->callTableAction('approve', $request, data: ['limit' => 32, 'note' => 'Up to 32 for now.'])->assertHasNoTableActionErrors();
    expect(app(Quotas::class)->limit($org->id, 'compute.vcpus'))->toBe(32)
        ->and(QuotaRequestResource::getNavigationBadge())->toBeNull();
});

it('lets staff make marketplace apps: a script that is a valid cloud-init start, kept as versions', function (): void {
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops7@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff');
    $form = ['name' => 'cPanel & WHM', 'slug' => 'cpanel', 'summary' => 'The classic hosting control panel', 'category' => 'control_panels', 'images' => ['Ubuntu 24.04 LTS'],
        'min_memory_mb' => 2048, 'needs_public_ip' => true, 'install_minutes' => 30, 'is_enabled' => true, 'sort' => 1, 'ports' => [],
        'after_install' => 'Open WHM at https://{{public_ip}}:2087 and enter your cPanel licence.'];

    Livewire::test(ListApps::class)->callAction('create', data: [...$form, 'script' => 'curl install'])->assertHasActionErrors(['script']);
    Livewire::test(ListApps::class)
        ->callAction('create', data: [...$form, 'script' => "#!/bin/bash\ncd /home && curl -o latest -L https://securedownloads.cpanel.net/latest && sh latest"])->assertHasNoActionErrors();
    $app = App::query()->where('slug', 'cpanel')->sole();
    expect($app->imageNames())->toBe(['Ubuntu 24.04 LTS'])->and($app->latestVersion()?->version)->toBe(1)->and($app->latestVersion()?->created_by)->toBe('Ops');

    Livewire::test(ListApps::class)->mountTableAction('edit', $app)
        ->assertTableActionDataSet(['script' => "#!/bin/bash\ncd /home && curl -o latest -L https://securedownloads.cpanel.net/latest && sh latest", 'images' => ['Ubuntu 24.04 LTS']])
        ->setTableActionData(['script' => "#cloud-config\nruncmd:\n  - [sh, -c, 'curl -o /root/latest -L https://securedownloads.cpanel.net/latest && sh /root/latest']"])
        ->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($app->versions()->pluck('version')->all())->toBe([1, 2]);
});

it('shows the dashboard: figures, what needs attention (only what is waiting) and the glance cards', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops-dash@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    KycCheck::query()->create(['organization_id' => $org->id, 'requested_by' => $owner->id, 'provider' => 'simulated', 'method' => 'pan', 'status' => 'pending', 'provider_reference' => 'sim_d']);
    $this->actingAs($staff, 'staff');

    $this->get('/admin')->assertOk()->assertSee('Quota requests')->assertSee('Open CloudBill');
    Livewire::test(KpiOverview::class)->assertSee('New organizations')->assertSee('last 7 days');
    Livewire::test(NeedsAttention::class)->assertSee('Needs attention')->assertSee('Identity checks to review')->assertDontSee('Quota requests');
    Livewire::test(BillingCard::class)->assertSee('Wallets below the minimum');
    Livewire::test(ReadyToSell::class)->assertSee('Ready to sell')->assertSee('Everything offered can be sold.');
    Livewire::test(RegionsCard::class)->assertOk();
});

it('shows an organization as a profile card with its records in tabs, and quick views on the list', function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'cloudbill.tenant_slug' => 'jeev-demo']);
    app()->forgetInstance(CloudBillClient::class);
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    Http::fake([
        '*/billing-accounts/ba_9/credit' => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'wallet' => ['available' => $money('0.00'), 'cash' => $money('0.00'), 'reserved' => $money('0.00')]]]),
        '*/billing-accounts/ba_9/wallet' => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
        '*/billing-accounts/ba_9/unbilled-charges' => Http::response(['data' => ['currency' => 'INR', 'resources' => []]]),
        '*/invoices*' => Http::response(['data' => [['id' => 'in_1', 'number' => 'INV/26-27/00034', 'status' => 'paid', 'kind' => 'periodic', 'currency' => 'INR', 'issue_date' => '2026-12-03', 'total' => '2948.82',
            'billing_account_id' => 'ba_9']], 'meta' => ['has_more' => false]]),
        '*' => Http::response(['data' => []]),
    ]);
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops-org@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create(['name' => 'Ravi Menon'])->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    BillingProfile::for($org)->forceFill(['cloudbill_customer_id' => 'cus_9', 'cloudbill_billing_account_id' => 'ba_9', 'payment_model' => 'prepaid', 'currency' => 'INR',
        'ready_for_service' => false, 'readiness_reason' => 'awaiting_top_up', 'onboarded_at' => now()])->save();
    $this->actingAs($staff, 'staff');

    Livewire::test(ListOrganizations::class)->assertSee('Ravi Menon')->assertSee('Waiting for funds')
        ->set('activeTab', 'funds')->assertCanSeeTableRecords([$org])
        ->set('activeTab', 'setting_up')->assertCanNotSeeTableRecords([$org]);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->assertSee('Globex')->assertSee('Owner: Ravi Menon')->assertSee('Waiting for funds')->assertSee('₹0.00')->assertSee('cus_9')
        ->assertActionVisible('openCloudBill');
    expect(CloudBillLinks::direct('customers/cus_9'))->toEndWith('/jeev-demo/customers/cus_9');
});

it('opens CloudBill signed in as the same staff member, or the plain page when CloudBill does not know them', function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'cloudbill.tenant_slug' => 'jeev-demo', 'cloudbill.admin_url' => 'https://bill.example/admin']);
    app()->forgetInstance(CloudBillClient::class);
    Http::fake([
        '*/staff-sign-in-links' => Http::sequence()
            ->push(['data' => ['object' => 'staff_sign_in_link', 'url' => 'https://bill.example/staff-sign-in/'.str_repeat('a', 64), 'expires_at' => '2026-12-03T10:02:00.000000Z']], 201)
            ->push(['errors' => [['field' => 'email', 'code' => 'invalid', 'message' => 'No active staff member of this tenant has this email.']]], 422),
        '*/reports/billing-summary*' => Http::response(['data' => ['object' => 'billing_summary', 'timezone' => 'Asia/Kolkata', 'currencies' => [
            ['currency' => 'INR', 'collected_this_month' => ['amount' => '124500.0000', 'currency' => 'INR'], 'receivables' => ['amount' => '38200.0000', 'currency' => 'INR'],
                'overdue' => ['amount' => '18400.0000', 'currency' => 'INR'], 'overdue_invoices' => 7]]]]),
    ]);
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops-cb@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff');

    $this->get(CloudBillLinks::customer('cus_9'))->assertRedirect('https://bill.example/staff-sign-in/'.str_repeat('a', 64));
    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/staff-sign-in-links') && $r['email'] === 'ops-cb@jeev.cloud' && $r['path'] === 'customers/cus_9');
    $this->get(CloudBillLinks::invoice('in_1'))->assertRedirect('https://bill.example/admin/jeev-demo/invoices/in_1');
    $this->get(route('filament.admin.cloudbill', ['to' => '../../evil']))->assertRedirect('https://bill.example/admin/jeev-demo');

    Livewire::test(BillingCard::class)->assertSee('₹1,24,500.00')->assertSee('₹18,400.00')->assertSee('7 invoice(s)');
    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->get(CloudBillLinks::home())->assertRedirect('/admin/login');
});

it('follows Branding: the admin\'s name, the site info and the emails\' footer', function (): void {
    Brand::current()->update(['name' => 'Acme Cloud', 'website_url' => 'https://acme.example', 'status_page_url' => 'https://status.acme.example']);
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops-brand@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff')->get('/admin')->assertOk()->assertSee('Acme Cloud admin');
    $this->getJson('/api/v1/site')->assertJsonPath('data.brand.status_page_url', 'https://status.acme.example')->assertJsonPath('data.brand.logo_dark_url', null);
    $html = (string) EmailTemplates::mail('account.welcome', ['name' => 'Asha'])->render();
    expect($html)->toContain('https://status.acme.example')->toContain('Service status')->toContain('Welcome to Acme Cloud');
});
