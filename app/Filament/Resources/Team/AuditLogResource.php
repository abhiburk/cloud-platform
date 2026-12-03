<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team;

use App\Filament\Concerns\GatedByRole;
use App\Models\AdminAuditLog;
use App\Support\AdminAudit;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** The admin audit log (docs/ADMIN_PLAN.md §7.3): who changed what, when. Read-only; admins only. */
class AuditLogResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = AdminAuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $modelLabel = 'change';

    protected static ?string $pluralModelLabel = 'Audit log';

    protected static ?string $slug = 'audit-log';

    protected static ?int $navigationSort = 1;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Every change staff made to products, prices, regions, connections, customers and staff. Secrets are never recorded.';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')->label('When')->dateTime(),
            TextEntry::make('staff_name')->label('Who')->placeholder('—'),
            TextEntry::make('subject')->label('What')->state(fn (AdminAuditLog $l): string => "{$l->subject_type}: {$l->subject_label} ({$l->action})"),
            TextEntry::make('changes')->label('Changes')->columnSpanFull()->listWithLineBreaks()
                ->state(fn (AdminAuditLog $l): array => array_map(fn (string $k, array $v): string => "{$k}: ".self::show($v[0]).' → '.self::show($v[1]), array_keys($l->changes), $l->changes)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
            TextColumn::make('staff_name')->label('Who')->placeholder('—')->searchable(),
            TextColumn::make('action')->badge()->color(fn (string $state): string => match ($state) {
                'created' => 'success', 'deleted' => 'danger', default => 'gray'
            }),
            TextColumn::make('subject_label')->label('What')->weight('semibold')->searchable()->description(fn (AdminAuditLog $l): string => $l->subject_type),
            TextColumn::make('changes')->label('Changed')->state(fn (AdminAuditLog $l): string => implode(', ', array_slice(array_keys($l->changes), 0, 4)).(count($l->changes) > 4 ? ' …' : ''))->wrap(),
        ])->filters([
            SelectFilter::make('subject_type')->label('Kind')->options(array_combine(array_values(AdminAudit::SUBJECTS), array_values(AdminAudit::SUBJECTS))),
            SelectFilter::make('action')->options(['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted']),
        ])->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListAuditLog::route('/')];
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'yes' : 'no',
            is_array($value) => (string) json_encode($value),
            default => mb_strimwidth((string) $value, 0, 120, '…'),
        };
    }
}
