<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marketplace\Pages;

use App\Filament\Resources\Marketplace\AppResource;
use App\Models\Staff;
use Filament\Resources\Pages\EditRecord;
use Modules\Marketplace\Application\Apps;
use Modules\Marketplace\Domain\App;

/** The script and images live in their own tables: the script as versions (a change is a new one), the images by name. */
class EditApp extends EditRecord
{
    protected static string $resource = AppResource::class;

    /** @var array{script: string, images: list<string>} */
    private array $extra = ['script' => '', 'images' => []];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var App $app */
        $app = $this->getRecord();

        return [...$data, 'script' => $app->latestVersion()->script ?? '', 'images' => $app->imageNames()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->extra = ['script' => (string) ($data['script'] ?? ''), 'images' => array_values(array_map('strval', (array) ($data['images'] ?? [])))];
        unset($data['script'], $data['images']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var App $app */
        $app = $this->getRecord();
        $apps = app(Apps::class);
        $apps->setImages($app, $this->extra['images']);
        $staff = auth('staff')->user();
        $apps->saveScript($app, $this->extra['script'], $staff instanceof Staff ? $staff->name : 'staff');
    }
}
