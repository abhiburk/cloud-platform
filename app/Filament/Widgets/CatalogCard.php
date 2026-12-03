<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Catalog\ImageResource;
use App\Filament\Resources\Catalog\SizeResource;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Size;

/** What is offered, and what the cloud no longer has or CloudBill cannot price yet. */
class CatalogCard extends GlanceCard
{
    protected static ?int $sort = 5;

    protected function card(): array
    {
        return ['icon' => 'heroicon-o-squares-2x2', 'heading' => 'Catalogue', 'description' => null, 'link' => null, 'rows' => [
            ['label' => 'Sizes offered', 'value' => (string) Size::query()->where('is_enabled', true)->count(), 'url' => SizeResource::getUrl('index')],
            ['label' => 'Sizes without a CloudBill price', 'value' => (string) Size::query()->whereNull('missing_at')->whereNull('cloudbill_offering')->count(), 'url' => SizeResource::getUrl('index')],
            ['label' => 'Images offered', 'value' => (string) Image::query()->where('is_enabled', true)->count(), 'url' => ImageResource::getUrl('index')],
            ['label' => 'Missing in the cloud', 'value' => (string) (Size::query()->whereNotNull('missing_at')->count() + Image::query()->whereNotNull('missing_at')->count())],
        ], 'note' => null];
    }
}
