<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Throwable;

/**
 * A plan's availability by region (docs/ADMIN_PLAN.md S3a): per region, the compute offering of that zone's cloud the
 * plan uses (a fixed one with the same vCPU and memory, or a custom one that takes the plan's), with its status.
 */
final class PlanOfferings
{
    /** @return array{query: \Closure(): Builder<covariant \Illuminate\Database\Eloquent\Model>, columns: list<TextColumn>, sort: string, empty: string, actions: list<Action>} */
    public static function table(string $sizeId): array
    {
        $plan = Size::query()->findOrFail($sizeId);

        return [
            'query' => fn (): Builder => Region::query()->with('connection')->whereHas('connection', fn ($q) => $q->whereJsonContains('services', 'virtual_machines')),
            'sort' => 'sort', 'empty' => 'No region runs on a connection that provides virtual machines yet.',
            'columns' => [
                TextColumn::make('name')->label('Region')->weight('semibold')->description(fn (Region $r): string => $r->code.($r->is_enabled ? '' : ' · hidden')),
                TextColumn::make('connection.name')->label('Connection'),
                TextColumn::make('offering')->label('Compute offering')->placeholder('—')->state(fn (Region $r): ?string => self::offeringLabel($plan, $r)),
                TextColumn::make('status')->label('Status')->badge()->state(fn (Region $r): string => self::status($plan, $r))
                    ->color(fn (string $state): string => match ($state) {
                        'Ready', 'Ready (custom)' => 'success', 'Not available here' => 'gray', default => 'danger'
                    }),
            ],
            'actions' => [self::set($plan), self::remove($plan)],
        ];
    }

    /** In each region without one, the only fixed offering with the plan's vCPU, memory and boot disk. Returns how many were set. */
    public static function suggest(Size $plan): int
    {
        $set = 0;
        foreach (Region::query()->with('connection.provider')->get() as $region) {
            if ($region->connection === null || ! $region->connection->offers('virtual_machines') || $plan->offeringIn($region->id) !== null) {
                continue;
            }
            try {
                $matches = array_values(array_filter(app(Connections::class)->for($region->connection)->computeOfferings(),
                    static fn ($o): bool => $o->cpu === $plan->cpu && $o->memoryMb === $plan->memory_mb && $o->diskGb === $plan->disk_gb));
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }
            if (count($matches) === 1) {
                ProductOffering::query()->create(['product_type' => ProductOffering::PLAN, 'product_id' => $plan->id, 'region_id' => $region->id,
                    'offering_id' => $matches[0]->id, 'details' => ['name' => $matches[0]->name]]);
                $set++;
            }
        }

        return $set;
    }

    private static function set(Size $plan): Action
    {
        return Action::make('setOffering')->label(fn (Region $record): string => $plan->offeringIn($record->id) === null ? 'Make available' : 'Change')
            ->icon('heroicon-o-pencil-square')->modalHeading(fn (Region $record): string => "{$plan->name} in {$record->name}")
            ->modalDescription("The compute offering of this zone's cloud to deploy {$plan->name} with ({$plan->cpu} vCPU, ".($plan->memory_mb / 1024).' GB). A custom offering takes the plan\'s vCPU and memory.')
            ->fillForm(fn (Region $record): array => ['offering_id' => $plan->offeringIn($record->id)?->offering_id])
            ->schema(fn (Region $record): array => [Select::make('offering_id')->label('Compute offering')->required()->native(false)->searchable()
                ->options(fn (): array => collect(self::inventory($record))->mapWithKeys(fn (InventoryItem $i): array => [$i->id => $i->name.' · '.($i->details['CPU'] ?? '?').' vCPU · '.($i->details['Memory'] ?? '?')])->all())])
            ->action(function (Region $record, array $data) use ($plan): void {
                $item = collect(self::inventory($record))->firstWhere('id', $data['offering_id']);
                ProductOffering::query()->updateOrCreate(['product_type' => ProductOffering::PLAN, 'product_id' => $plan->id, 'region_id' => $record->id],
                    ['offering_id' => (string) $data['offering_id'], 'details' => ['name' => $item?->name, 'custom' => ($item?->details['CPU'] ?? null) === 'custom']]);
                Notification::make()->success()->title("{$plan->name} is available in {$record->name}")->send();
            });
    }

    private static function remove(Size $plan): Action
    {
        return Action::make('removeOffering')->label('Remove')->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
            ->visible(fn (Region $record): bool => $plan->offeringIn($record->id) !== null)
            ->modalDescription('Customers can no longer choose this plan here. Machines already on it keep running.')
            ->action(fn (Region $record) => ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $plan->id)->where('region_id', $record->id)->delete());
    }

    private static function offeringLabel(Size $plan, Region $region): ?string
    {
        $mapped = $plan->offeringIn($region->id);

        return $mapped === null ? null : (string) ($mapped->details['name'] ?? collect(self::inventory($region))->firstWhere('id', $mapped->offering_id)->name ?? $mapped->offering_id);
    }

    private static function status(Size $plan, Region $region): string
    {
        $mapped = $plan->offeringIn($region->id);
        if ($mapped === null) {
            return 'Not available here';
        }
        $item = collect(self::inventory($region))->firstWhere('id', $mapped->offering_id);
        if ($item === null) {
            return 'Offering missing in the cloud';
        }
        if (($item->details['CPU'] ?? null) === 'custom') {
            return 'Ready (custom)';
        }

        return (int) ($item->details['CPU'] ?? 0) === $plan->cpu && self::memoryMb($item->details['Memory'] ?? '') === $plan->memory_mb ? 'Ready' : 'Specs differ';
    }

    /** @return list<InventoryItem> the region's compute offerings (cached), none when its cloud cannot be read */
    private static function inventory(Region $region): array
    {
        try {
            return $region->connection === null ? [] : app(Connections::class)->inventory($region->connection->loadMissing('provider'), InventoryKind::ComputeOfferings);
        } catch (Throwable) {
            return [];
        }
    }

    private static function memoryMb(string $label): int
    {
        return (int) round(((float) $label) * 1024);
    }
}
