<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageBackupPlans;
use App\Filament\Resources\Catalog\Pages\ManageStorageClasses;
use App\Filament\Resources\Catalog\Pages\ViewBackupPlan;
use App\Filament\Support\ProductAvailability;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Backup plans (docs/ADMIN_PLAN.md S3d): Daily, Weekly… each mapped per region to a backup offering. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-backup@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $connection = Region::query()->first()->connection;
    $connection->update(['services' => [...$connection->services, 'backups']]);
});

it('makes backup plans on their own page and maps them to a backup offering per region', function (): void {
    Livewire::test(ManageBackupPlans::class)->callAction('create', data: ['name' => 'Daily, kept 7 days', 'code' => 'backup_daily', 'sort' => 1])->assertHasNoActionErrors();
    $daily = Extra::query()->where('code', 'backup_daily')->sole();
    expect($daily)->kind->toBe(Extra::BACKUP_PLAN)->quantity_basis->toBe('gb');
    Livewire::test(ManageStorageClasses::class)->assertDontSee('Daily, kept 7 days');

    expect(ProductAvailability::backupPlan($daily)->suggest())->toBe(Region::query()->count())
        ->and(ProductOffering::query()->where('product_type', ProductOffering::BACKUP_PLAN)->pluck('offering_id')->unique()->all())->toBe(['bo-daily']);
    Livewire::test(ViewBackupPlan::class, ['record' => $daily->id])->assertOk()->assertSee('Daily backup (7 kept)')->assertSee('Ready');
});
