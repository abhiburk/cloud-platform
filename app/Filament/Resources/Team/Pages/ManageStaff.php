<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Team\StaffResource;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Str;

class ManageStaff extends ManageRecords
{
    use DescribedList;

    protected static string $resource = StaffResource::class;

    protected function getHeaderActions(): array
    {
        // A one-time password shown once to the admin adding them; they change it and set up two-factor at sign-in.
        return [CreateAction::make()->label('Add staff member')
            ->mutateDataUsing(function (array $data): array {
                $password = Str::password(20, symbols: false);
                Notification::make()->success()->persistent()->title('Give them this one-time password')->body($password.' — shown once.')->send();

                return [...$data, 'password' => $password];
            })];
    }
}
