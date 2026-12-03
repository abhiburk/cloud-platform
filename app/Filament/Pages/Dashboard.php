<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\CloudBillLinks;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;

/** The admin home, laid out as CloudBill's: a greeting, quick actions, key figures, what needs attention, then glances. */
class Dashboard extends BaseDashboard
{
    public function getColumns(): int|array
    {
        return ['default' => 1, 'xl' => 6];
    }

    public function getSubheading(): ?string
    {
        $hour = (int) CarbonImmutable::now(config()->string('app.timezone'))->format('G');
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
        $user = Filament::auth()->user();
        $name = $user instanceof Staff ? $user->name : '';

        return trim("{$greeting}, {$name}").'. Here is how '.config()->string('app.name').' is doing.';
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('openCloudBill')->label('Open CloudBill')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')
                ->url(CloudBillLinks::home(), shouldOpenInNewTab: true)->visible(fn (): bool => auth('staff')->user()?->role->sees('Billing') ?? false),
        ];
    }
}
