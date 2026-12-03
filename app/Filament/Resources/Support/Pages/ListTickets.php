<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Support\TicketResource;
use Filament\Resources\Pages\ListRecords;

class ListTickets extends ListRecords
{
    use DescribedList;

    protected static string $resource = TicketResource::class;
}
