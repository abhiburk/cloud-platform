<?php

declare(strict_types=1);

namespace App\Filament\Resources\CloudBillEvents\Pages;

use App\Filament\Resources\CloudBillEvents\CloudBillEventResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Resources\Pages\ListRecords;

class ListCloudBillEvents extends ListRecords
{
    use DescribedList;

    protected static string $resource = CloudBillEventResource::class;
}
