<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\ImageResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\ProductAvailability;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Compute\Domain\Machine;

/** One image (CloudBill's detail layout): OS, sign-in and licence, then the template it uses in each region. */
class ViewImage extends DetailRecordPage
{
    protected static string $resource = ImageResource::class;

    public function getTitle(): string
    {
        return $this->image()->name;
    }

    protected function summary(): array
    {
        $i = $this->image()->loadMissing('licence');
        $regions = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('product_id', $i->id)->count();
        $access = $i->access();

        return [
            'icon' => 'heroicon-o-command-line',
            'chips' => [[ucfirst($i->os_family).' › '.($i->os_name ?? $i->name), null], [$i->is_enabled ? 'Offered' : 'Hidden', $i->is_enabled ? 'success' : null],
                [$regions === 0 ? 'In no region yet' : "In {$regions} region".($regions === 1 ? '' : 's'), $regions === 0 ? 'warning' : null]],
            'description' => 'Customers see it in a region only where it has a template below and the region is offered.',
            'stats' => [[$i->os_version ?? '—', 'Version'], [$i->min_disk_gb.' GB', 'Minimum disk'], [Machine::query()->where('image_id', $i->id)->whereNull('destroyed_at')->count(), 'Machines on it']],
            'details' => [
                ['Sign in', strtoupper((string) $access['protocol']).' as '.$i->defaultUsername().' on port '.$i->loginPort()],
                ['Licence', $i->licence->name ?? 'None'],
                ['SSH key', ['provider' => 'The cloud\'s key pair', 'user_data' => 'Startup script', 'none' => 'Not supported'][$i->sshKeyMethod()]],
                ['Startup script', $i->userDataSupported() ? 'Yes' : 'No'],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'image.regions', 'title' => 'Availability by region', 'icon' => 'heroicon-o-globe-asia-australia',
            'description' => 'The template of each region\'s zone that machines from this image are created with.']];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Suggest matches')->icon('heroicon-o-sparkles')->color('gray')->requiresConfirmation()
                ->modalDescription('In each region without one, uses the zone\'s template with the same name, if there is exactly one.')
                ->action(function (): void {
                    $n = ProductAvailability::image($this->image())->suggest();
                    Notification::make()->success()->title($n === 0 ? 'No new matches' : "Matched in {$n} region(s)")->send();
                }),
            EditAction::make()->icon('heroicon-o-pencil-square'),
        ];
    }

    private function image(): Image
    {
        $record = $this->getRecord();

        return $record instanceof Image ? $record : throw new LogicException('Not an image.');
    }
}
