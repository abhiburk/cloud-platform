<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Team\AuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditLog extends ListRecords
{
    use DescribedList;

    protected static string $resource = AuditLogResource::class;
}
