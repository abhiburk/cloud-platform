<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Modules\Catalog\Application\CatalogSync;
use Throwable;

/** "Sync from cloud" for the catalog lists: copies new regions, images and sizes from the provider (hidden at first). */
final class SyncFromCloud
{
    public static function make(): Action
    {
        return Action::make('syncFromCloud')->label('Sync from cloud')->icon(Heroicon::OutlinedArrowPath)
            ->action(function (CatalogSync $sync): void {
                try {
                    $c = $sync->sync();
                    Notification::make()->success()->title('Catalog synced')
                        ->body("New: {$c['regions']} regions, {$c['images']} images, {$c['sizes']} sizes, {$c['network_offerings']} network offerings (hidden until you enable them). No longer offered: {$c['missing']}.")->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('The cloud could not be reached')->body('Nothing was changed. Try again in a minute.')->send();
                }
            });
    }
}
