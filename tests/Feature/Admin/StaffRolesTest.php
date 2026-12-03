<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageSizes;
use App\Filament\Resources\Team\Pages\ListAuditLog;
use App\Filament\Resources\Team\Pages\ManageStaff;
use App\Models\AdminAuditLog;
use App\Models\Staff;
use App\Models\StaffRole;
use Livewire\Livewire;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Staff roles and the audit log (docs/ADMIN_PLAN.md §7.3). */

function staffAs(StaffRole $role): Staff
{
    return Staff::query()->create(['name' => ucfirst($role->value), 'email' => "{$role->value}-r@jeev.cloud", 'password' => 'a long staff password', 'is_active' => true, 'role' => $role]);
}

it('shows each role only its parts of the admin, by menu and by URL', function (): void {
    $this->actingAs(staffAs(StaffRole::Support), 'staff');
    $this->get('/admin/support/tickets')->assertOk();
    $this->get('/admin/catalog/sizes')->assertForbidden();
    $this->get('/admin/team')->assertForbidden();
    $this->get('/admin')->assertOk()->assertSee('Tickets')->assertDontSee('Compute plans')->assertDontSee('Open CloudBill');

    $this->flushSession();
    $this->actingAs(staffAs(StaffRole::Finance), 'staff');
    $this->get('/admin/catalog/extras')->assertOk();            // Services & pricing
    $this->get('/admin/catalog/sizes')->assertForbidden();      // Products
    $this->get('/admin')->assertSee('Open CloudBill');

    $this->flushSession();
    $this->actingAs(staffAs(StaffRole::Operations), 'staff');
    $this->get('/admin/catalog/sizes')->assertOk();
    $this->get('/admin/audit-log')->assertForbidden();
});

it('lets admins add staff with a role, and logs who changed what without secrets', function (): void {
    $admin = Staff::query()->create(['name' => 'Asha', 'email' => 'asha@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    expect($admin->refresh()->role)->toBe(StaffRole::Admin);   // existing and new staff default to admin
    $this->actingAs($admin, 'staff');

    Livewire::test(ManageStaff::class)->callAction('create', data: ['name' => 'Ravi', 'email' => 'ravi@jeev.cloud', 'role' => 'support', 'is_active' => true])->assertHasNoActionErrors();
    $ravi = Staff::query()->where('email', 'ravi@jeev.cloud')->sole();
    expect($ravi->role)->toBe(StaffRole::Support);
    $created = AdminAuditLog::query()->where('subject_id', $ravi->id)->sole();
    expect($created->staff_name)->toBe('Asha')->and($created->action)->toBe('created')->and($created->changes['password'])->toBe(['(hidden)', '(changed)'])
        ->and(json_encode($created->changes))->not->toContain('$2y$');

    app(SimulatedCatalog::class)->seed();
    importCatalog();   // run as Asha: logged too
    $plan = Size::query()->where('code', 'starter')->sole();
    Livewire::test(ManageSizes::class)->callTableAction('edit', $plan, data: ['name' => 'Starter S', 'tier_id' => $plan->tier_id, 'sort' => 1])->assertHasNoTableActionErrors();
    $change = AdminAuditLog::query()->where('subject_id', $plan->id)->where('action', 'updated')->latest('created_at')->first();
    expect($change->changes['name'])->toBe(['Starter', 'Starter S']);

    // Connection credentials are never written.
    Connection::query()->first()->update(['credentials' => ['api_key' => 'k-123', 'secret_key' => 's-456']]);
    expect(json_encode(AdminAuditLog::query()->where('subject_type', 'Connection')->get()->pluck('changes')))->not->toContain('k-123')->not->toContain('s-456');

    Livewire::test(ListAuditLog::class)->assertSee('Starter S')->assertSee('Asha');

    // Changes outside the admin (a customer, a job) are not staff changes.
    auth('staff')->logout();
    $plan->update(['name' => 'Starter X']);
    expect(AdminAuditLog::query()->where('subject_id', $plan->id)->count())->toBe(AdminAuditLog::query()->where('subject_id', $plan->id)->where('staff_name', 'Asha')->count());
});
