<?php

declare(strict_types=1);

namespace App\Filament\Resources\CloudBillEvents;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Resources\CloudBillEvents\Pages\ListCloudBillEvents;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Billing\Domain\CloudBillEvent;

/** The CloudBill webhook inbox: every signed event received, once, and whether it was processed. Read-only. */
class CloudBillEventResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = CloudBillEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Webhooks CloudBill sent and how each was handled. Duplicates and failures are kept for checking.';

    protected static ?string $navigationLabel = 'CloudBill webhooks';

    protected static ?string $modelLabel = 'CloudBill webhook';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('type')->fontFamily('mono')->searchable(),
                TextColumn::make('id')->label('Event')->fontFamily('mono')->copyable()->limit(18),
                TextColumn::make('received_at')->label('Received')->dateTime('j M Y, H:i:s')->sortable(),
                TextColumn::make('processed_at')->label('Processed')->dateTime('H:i:s')->placeholder('Not yet')->badge()->color(fn ($state) => $state === null ? 'warning' : 'success'),
            ])
            ->filters([
                SelectFilter::make('type')->options(fn (): array => CloudBillEvent::query()->distinct()->orderBy('type')->pluck('type', 'type')->all()),
                TernaryFilter::make('processed')->queries(true: fn (Builder $q) => $q->whereNotNull('processed_at'), false: fn (Builder $q) => $q->whereNull('processed_at')),
            ])
            ->recordActions([
                Action::make('payload')->label('Payload')->icon(Heroicon::OutlinedCodeBracket)->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(fn (CloudBillEvent $record) => new HtmlString('<pre style="font-size:12px;white-space:pre-wrap;word-break:break-all">'
                        .e((string) json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'</pre>')),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListCloudBillEvents::route('/')];
    }
}
