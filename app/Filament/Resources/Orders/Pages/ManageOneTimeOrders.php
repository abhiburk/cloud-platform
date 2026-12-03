<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OneTimeOrderResource;
use Filament\Resources\Pages\ManageRecords;

class ManageOneTimeOrders extends ManageRecords
{
    protected static string $resource = OneTimeOrderResource::class;
}
