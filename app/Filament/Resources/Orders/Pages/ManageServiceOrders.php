<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Orders\ServiceOrderResource;
use Filament\Resources\Pages\ManageRecords;

class ManageServiceOrders extends ManageRecords
{
    use DescribedList;

    protected static string $resource = ServiceOrderResource::class;
}
