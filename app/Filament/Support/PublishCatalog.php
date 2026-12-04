<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Modules\Catalog\Application\CatalogPublisher;
use Modules\Infrastructure\Application\Background;

/**
 * The catalog in CloudBill (CloudBill ADR-0064): "Publish to CloudBill" on the product lists (everything again), and
 * a publish of what changed right after a product is saved. CloudBill then prices the offerings (Offering prices).
 */
final class PublishCatalog
{
    public static function action(): Action
    {
        return Action::make('publishCatalog')->label('Publish to CloudBill')->icon('heroicon-o-arrow-up-tray')->color('gray')
            ->requiresConfirmation()->modalDescription('Sends every product to CloudBill as its offering (name, service, unit). Prices are set in CloudBill, under Offering prices.')
            ->action(function (CatalogPublisher $publisher): void {
                $r = $publisher->publishAll(force: true);
                Notification::make()->{$r['failed'] === 0 ? 'success' : 'warning'}()
                    ->title("Published {$r['published']} to CloudBill".($r['failed'] > 0 ? ", {$r['failed']} failed (retried every few minutes)" : ''))->send();
            });
    }

    /** After a product is saved: what changed goes to CloudBill after the response. */
    public static function soon(): void
    {
        Background::run(static fn () => app(CatalogPublisher::class)->publishAll());
    }
}
