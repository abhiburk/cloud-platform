<?php

declare(strict_types=1);

namespace App\Filament\Resources\CloudBillEvents\Pages;

use App\Filament\Resources\CloudBillEvents\CloudBillEventResource;
use Filament\Resources\Pages\ListRecords;

class ListCloudBillEvents extends ListRecords
{
    protected static string $resource = CloudBillEventResource::class;
}
