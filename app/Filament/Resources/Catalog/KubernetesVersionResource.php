<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Kubernetes\Domain\KubernetesVersion;

/**
 * Products → Kubernetes versions (docs/KUBERNETES.md): the versions each connection's cloud runs, synced from it;
 * staff choose which customers can create clusters with. Adding a version is done in CloudStack (root admin).
 */
class KubernetesVersionResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = KubernetesVersion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Kubernetes versions';

    protected static ?int $navigationSort = 20;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'The Kubernetes versions your clouds run, synced every hour. Switch on the ones customers can create clusters with; each needs the minimum vCPU and memory per node shown. To add a version, add it in CloudStack (as root) and sync.';

    public static function table(Table $table): Table
    {
        return $table->defaultSort('semantic_version', 'desc')
            ->columns([
                TextColumn::make('name')->label('Version')->weight('semibold')->description(fn (KubernetesVersion $v): string => $v->semantic_version)->searchable(),
                TextColumn::make('connection.name')->label('Cloud'),
                TextColumn::make('min_cpu')->label('Per node')->formatStateUsing(fn (KubernetesVersion $v): string => "{$v->min_cpu} vCPU · ".rtrim(rtrim(number_format($v->min_memory_mb / 1024, 1), '0'), '.').' GB at least'),
                IconColumn::make('supports_ha')->label('HA')->boolean(),
                IconColumn::make('supports_autoscaling')->label('Autoscaling')->boolean(),
                TextColumn::make('missing_at')->label('In the cloud')->badge()->state(fn (KubernetesVersion $v): string => $v->missing_at === null ? 'Ready' : 'Gone or not ready')
                    ->color(fn (string $state): string => $state === 'Ready' ? 'success' : 'warning'),
                ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (KubernetesVersion $v): bool => $v->missing_at !== null),
            ])
            ->filters([TernaryFilter::make('is_enabled')->label('Offered')]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageKubernetesVersions::route('/')];
    }
}
