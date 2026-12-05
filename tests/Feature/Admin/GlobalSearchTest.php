<?php

declare(strict_types=1);

use App\Filament\Support\AdminSearch;
use App\Livewire\CommandPalette;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Organizations\Application\OrganizationService;
use Modules\Support\Application\Tickets;
use Modules\Support\Domain\Ticket;

/* The admin's top-bar search (docs/ADMIN_PLAN.md §7.8). */

function searched(string $query): array
{
    return app(AdminSearch::class)->getResults($query)?->getCategories()->map(fn ($results) => collect($results)->map(fn ($r) => (string) $r->title)->all())->filter()->all() ?? [];
}

it('finds organizations, machines by IP, tickets by number and invoices by number, as the role allows', function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    Http::fake(fn ($request) => Http::response(['data' => str_contains('INV-0042', (string) ($request['q'] ?? '')) && ($request['q'] ?? '') !== ''
        ? [['id' => 'inv_9', 'number' => 'INV-0042', 'status' => 'open', 'billing_account_id' => 'ba_1', 'currency' => 'INR', 'total' => '1180.00']] : []]));
    $owner = User::factory()->create(['email' => 'priya@globex.test'])->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex Labs');
    BillingProfile::for($org)->forceFill(['cloudbill_billing_account_id' => 'ba_1'])->save();
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    DB::table('machines')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $org->id, 'project_id' => DB::table('projects')->where('organization_id', $org->id)->value('id'),
        'name' => 'web-01', 'region_id' => Region::query()->value('id'), 'image_id' => Image::query()->value('id'),
        'size_id' => Size::query()->value('id'), 'cpu' => 1, 'memory_mb' => 1024, 'status' => 'running', 'public_ip' => '203.0.113.7', 'billing_cycle' => 'hourly',
        'price_reference' => json_encode(['offering' => 'x']), 'created_at' => now(), 'updated_at' => now()]);
    Notification::fake();
    $ticket = app(Tickets::class)->open($org, $owner, ['subject' => 'Cannot reach my machine', 'category' => array_key_first(Ticket::CATEGORIES), 'priority' => array_key_first(Ticket::PRIORITIES), 'body' => 'It times out.'], []);

    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-s@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    expect(searched('globex'))->toBe(['Organizations' => ['Globex Labs']])
        ->and(searched('priya@globex'))->toBe(['Organizations' => ['Globex Labs']])
        ->and(searched('203.0.113.7'))->toBe(['Machines' => ['web-01']])
        ->and(searched($ticket->reference()))->toBe(['Tickets' => ["{$ticket->reference()} · Cannot reach my machine"]])
        ->and(searched('INV-0042'))->toBe(['Invoices' => ['INV-0042']])
        ->and(searched('g'))->toBe([]);

    $this->actingAs(Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi-s@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true, 'role' => StaffRole::Finance]), 'staff');
    expect(searched('Cannot reach'))->toBe([]);   // finance doesn't see support
});

it('finds pages of the menu by name, only those the staff member sees', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-p@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    expect(searched('organi')['Pages'] ?? [])->toContain('Organizations')
        ->and(searched('compute')['Pages'] ?? [])->toContain('Compute plans');
    $this->actingAs(Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi-p@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true, 'role' => StaffRole::Finance]), 'staff');
    expect(searched('staff')['Pages'] ?? [])->toBe([]);   // finance doesn't see staff screens
});

it('opens a search modal that suggests everyday pages, then finds records and pages', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-m@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Livewire::test(CommandPalette::class)->assertSeeInOrder(['Go to', 'Organizations', 'Tickets'])
        ->set('query', 'compute')->assertSee('Compute plans')->assertDontSee('Go to')
        ->set('query', 'zzz-nothing')->assertSee('Nothing found');
});
