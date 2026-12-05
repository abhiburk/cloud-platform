<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/**
 * A product's prices, which live in CloudBill (CloudBill ADR-0064): the platform publishes the product as an offering
 * and staff price it there. Shown on the product lists and pages ("Hourly · Monthly" or "Not priced", linking to
 * CloudBill's Offering prices); a product is offered to customers only once it has a price.
 */
final class CloudBillPrice
{
    /** @return list<string> the billing options it has a price on ([] : none, or not sold on its own) */
    public static function options(Model $product): array
    {
        return method_exists($product, 'pricedOptions') ? $product->pricedOptions() : [];
    }

    /** It can be offered: priced in CloudBill, or free (a network type staff made free). */
    public static function priced(Model $product): bool
    {
        return method_exists($product, 'sellable') ? $product->sellable() : self::options($product) !== [];
    }

    public static function summary(Model $product): string
    {
        return match (true) {
            method_exists($product, 'isFree') && $product->isFree() => 'Free',
            self::options($product) !== [] => implode(' · ', self::options($product)).self::where($product),
            default => 'Not priced',
        };
    }

    /** Which books, when not only the default one: "· also Enterprise", "· only in Enterprise" (only its customers can buy it). */
    private static function where(Model $product): string
    {
        $books = method_exists($product, 'pricedBooks') ? $product->pricedBooks() : [];
        $others = array_values(array_diff($books, ['Default']));

        return match (true) {
            $others === [] => '',
            in_array('Default', $books, true) => ' · also '.implode(', ', $others),
            default => ' · only in '.implode(', ', $others),
        };
    }

    public static function column(): TextColumn
    {
        return TextColumn::make('cloudbill_price')->label('Price')->badge()
            ->state(fn (Model $record): string => self::summary($record))
            ->color(fn (string $state): string => match ($state) {
                'Not priced' => 'warning', 'Free' => 'gray', default => 'success'
            })
            ->url(fn (Model $record): ?string => self::link($record), shouldOpenInNewTab: true)
            ->tooltip('Prices are set in CloudBill (Offering prices)');
    }

    /** For a form or a details page: what it is priced on, and where to change it. */
    public static function entry(): TextEntry
    {
        return TextEntry::make('cloudbill_price')->label('Price')->badge()
            ->state(fn (?Model $record): string => $record === null ? 'Set in CloudBill once saved' : self::summary($record))
            ->color(fn (string $state): string => $state === 'Not priced' || str_starts_with($state, 'Set in') ? 'warning' : 'success')
            ->helperText(fn (?Model $record): string => ($record === null || ! method_exists($record, 'offeringCode') ? '' : 'Offering '.$record->offeringCode().'. ').'Prices are set in CloudBill, per billing option and currency; a product is offered once it has one.')
            ->hintAction(fn (?Model $record): ?Action => $record === null || self::link($record) === null ? null
                : Action::make('setPrices')->label('Set prices in CloudBill')->icon('heroicon-o-arrow-top-right-on-square')->url(self::link($record), shouldOpenInNewTab: true));
    }

    public static function link(Model $product): ?string
    {
        $code = method_exists($product, 'offeringCode') ? $product->offeringCode() : null;

        return is_string($code) ? CloudBillLinks::offeringPrices($code) : null;
    }
}
