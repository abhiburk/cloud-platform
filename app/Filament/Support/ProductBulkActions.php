<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;

/**
 * Bulk actions on product lists (docs/ADMIN_PLAN.md §7.5): offer or hide many at once (only those that can be sold:
 * available in a region and priced), and make many available in a region by matching each to that zone's offering.
 */
final class ProductBulkActions
{
    public static function group(): BulkActionGroup
    {
        return BulkActionGroup::make([self::offer(), self::hide(), self::mapToRegion()])->label('Selected');
    }

    private static function offer(): BulkAction
    {
        return BulkAction::make('offer')->label('Offer to customers')->icon('heroicon-o-eye')->requiresConfirmation()
            ->modalDescription('Only those available in a region and with a price are offered; the others are listed.')
            ->action(function (Collection $records): void {
                $skipped = [];
                foreach ($records as $p) {
                    if (self::sellable($p)) {
                        $p->forceFill(['is_enabled' => true])->save();
                    } else {
                        $skipped[] = (string) $p->getAttribute('name');
                    }
                }
                $offered = $records->count() - count($skipped);
                Notification::make()->title("{$offered} offered")->body($skipped === [] ? null : 'Not yet sellable (no region or no price): '.implode(', ', $skipped))
                    ->{$skipped === [] ? 'success' : 'warning'}()->send();
            })->deselectRecordsAfterCompletion();
    }

    private static function hide(): BulkAction
    {
        return BulkAction::make('hide')->label('Hide from customers')->icon('heroicon-o-eye-slash')->color('gray')->requiresConfirmation()
            ->modalDescription('Customers can no longer order them. What they already have keeps running and billing.')
            ->action(function (Collection $records): void {
                $records->each(fn (Model $p) => $p->forceFill(['is_enabled' => false])->save());
                Notification::make()->success()->title("{$records->count()} hidden")->send();
            })->deselectRecordsAfterCompletion();
    }

    private static function mapToRegion(): BulkAction
    {
        return BulkAction::make('mapToRegion')->label('Make available in a region')->icon('heroicon-o-globe-asia-australia')
            ->modalDescription('For each selected product without one there, uses the region\'s matching cloud offering (as Suggest matches). Those with no single match are listed to map by hand.')
            ->schema([Select::make('region_id')->label('Region')->required()->native(false)
                ->options(fn (): array => Region::query()->orderBy('sort')->orderBy('name')->get()->mapWithKeys(fn (Region $r): array => [$r->id => $r->name.($r->is_enabled ? '' : ' (hidden)')])->all())])
            ->action(function (Collection $records, array $data): void {
                $missing = [];
                $set = 0;
                foreach ($records as $p) {
                    $n = ProductAvailability::of($p)->suggest((string) $data['region_id']);
                    $set += $n;
                    if ($n === 0 && ! self::mappedIn($p, (string) $data['region_id'])) {
                        $missing[] = (string) $p->getAttribute('name');
                    }
                }
                Notification::make()->title("Available in the region: {$set} newly matched")->body($missing === [] ? null : 'No single match, map by hand: '.implode(', ', $missing))
                    ->{$missing === [] ? 'success' : 'warning'}()->send();
            })->deselectRecordsAfterCompletion();
    }

    private static function sellable(Model $p): bool
    {
        $mapped = ProductOffering::query()->where('product_id', $p->getKey())->exists();
        $priced = $p instanceof Image || ($p instanceof NetworkOffering && $p->kind === NetworkOffering::SHARED) || $p->getAttribute('cloudbill_offering') !== null || $p->getAttribute('term_offering') !== null;

        return $mapped && $priced;
    }

    private static function mappedIn(Model $p, string $regionId): bool
    {
        return ProductOffering::query()->where('product_id', $p->getKey())->where('region_id', $regionId)->exists();
    }
}
