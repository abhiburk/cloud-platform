<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure\Pages;

use App\Filament\Resources\DetailRecordPage;
use App\Filament\Resources\Infrastructure\CloudResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use LogicException;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Clouds;
use Modules\Infrastructure\Domain\Cloud;
use Throwable;

/** One cloud connection (CloudBill's detail layout): its status and what it supports, then its regions. */
class ViewCloud extends DetailRecordPage
{
    protected static string $resource = CloudResource::class;

    public function getTitle(): string
    {
        return $this->cloud()->name;
    }

    protected function summary(): array
    {
        $cloud = $this->cloud();
        $regions = Region::query()->where('cloud_id', $cloud->id)->pluck('id');
        $supports = [];
        try {
            $supports = $cloud->type->hasConnector() ? array_map(static fn (array $c): string => $c[0].($c[1] ? '' : ' — no'), app(Clouds::class)->for($cloud)->capabilities()->describe()) : [];
        } catch (Throwable) {
            // nothing to show while the connector cannot be used
        }

        return [
            'icon' => 'heroicon-o-server-stack',
            'chips' => [[$cloud->type->label(), null], [CloudResource::statusLabel($cloud->status), match ($cloud->status) {
                'connected' => 'success', 'error' => 'danger', 'unsupported' => 'warning', default => null
            }]],
            'description' => match ($cloud->status) {
                'connected' => 'Reachable. Regions on this cloud can be offered; their places, templates and sizes come from it.',
                'unsupported' => 'This kind of cloud has no connector in this release yet. Its details are saved; regions can use it once the connector arrives.',
                'error' => 'The last check failed: '.$cloud->last_error,
                default => 'Not checked yet. Use "Check now".',
            },
            'stats' => [
                [$regions->count(), 'Regions', Region::query()->where('cloud_id', $cloud->id)->where('is_enabled', true)->count().' offered'],
                [Machine::query()->whereIn('region_id', $regions)->where('status', MachineStatus::Running)->count(), 'Running machines'],
            ],
            'details' => [
                ['API address', (string) ($cloud->endpoint ?? '—')],
                ['Region place', $cloud->type->placeLabel()],
                ['Last checked', $cloud->last_checked_at?->timezone(config()->string('app.timezone'))->format('j M Y, H:i') ?? 'Never'],
                ['Supports', $supports],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'cloud.regions', 'title' => 'Regions', 'description' => 'Regions that run on this cloud, and the place each uses in it.',
            'icon' => 'heroicon-o-globe-asia-australia', 'count' => Region::query()->where('cloud_id', $this->cloud()->id)->count()]];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')->label('Check now')->icon('heroicon-o-signal')->color('gray')
                ->action(function (Clouds $clouds): void {
                    $ok = $clouds->check($this->cloud());
                    Notification::make()->{$ok ? 'success' : 'danger'}()->title($ok ? 'Connected' : 'Not connected')->body($ok ? null : $this->cloud()->last_error)->send();
                }),
            Action::make('import')->label('Import places as regions')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->visible(fn (): bool => $this->cloud()->status === 'connected')
                ->requiresConfirmation()->modalDescription('Adds a hidden region for each place of this cloud that is not a region yet. You then rename, set the country and offer each one.')
                ->action(function (CatalogSync $sync): void {
                    try {
                        $added = $sync->import($this->cloud());
                        Notification::make()->success()->title($added === 0 ? 'Nothing new' : "{$added} region(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            EditAction::make()->icon('heroicon-o-pencil-square')
                ->using(fn (Cloud $record, array $data): Cloud => tap($record)->update(CloudResource::withCredentials($data, $record)))
                ->after(fn (Cloud $record, Clouds $clouds) => $clouds->check($record)),
            ActionGroup::make([
                DeleteAction::make()->visible(fn (): bool => ! Region::query()->where('cloud_id', $this->cloud()->id)->exists())
                    ->modalDescription('Removes this connection. Only a cloud without regions can be removed.'),
            ])->icon('heroicon-m-ellipsis-vertical')->color('gray')->tooltip('More'),
        ];
    }

    private function cloud(): Cloud
    {
        $record = $this->getRecord();

        return $record instanceof Cloud ? $record : throw new LogicException('Not a cloud.');
    }
}
