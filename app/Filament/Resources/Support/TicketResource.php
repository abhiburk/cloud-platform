<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Staff;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Support\Application\ResponseTargets;
use Modules\Support\Domain\Attachment;
use Modules\Support\Domain\Message;
use Modules\Support\Domain\Ticket;

/** Support tickets (docs/SUPPORT.md §2): the queue staff work from, and each ticket's conversation. */
class TicketResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Ticket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Customers\' tickets, the ones nearest their answer-by time first.';

    protected static ?string $navigationLabel = 'Tickets';

    protected static ?int $navigationSort = 1;

    /** Status as staff say it (customers see "Waiting on you"). */
    public const array STAFF_STATUSES = ['open' => 'Our turn', 'waiting_on_customer' => 'Waiting on customer', 'resolved' => 'Resolved'];

    /** Tickets waiting for us; red when one is past its response target. */
    public static function getNavigationBadge(): ?string
    {
        $ours = Ticket::query()->where('status', 'open')->count();

        return $ours > 0 ? (string) $ours : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Ticket::query()->where('status', 'open')->where('respond_by', '<', now())->exists() ? 'danger' : 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $badge = fn (string $state): string => match ($state) {
            'open' => 'warning', 'waiting_on_customer' => 'info', default => 'gray'
        };

        return $table->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('respond_by IS NULL')->orderBy('respond_by')->orderByDesc('last_message_at'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['organization', 'assignee']))
            ->columns([
                TextColumn::make('subject')->label('Ticket')->weight('semibold')->searchable()->wrap()
                    ->description(fn (Ticket $t): string => "{$t->reference()} · {$t->organization->name}"),
                TextColumn::make('category')->formatStateUsing(fn (string $state): string => Ticket::CATEGORIES[$state] ?? $state),
                TextColumn::make('priority')->badge()->formatStateUsing(fn (string $state): string => Ticket::PRIORITIES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'urgent' => 'danger', 'high' => 'warning', default => 'gray'
                    }),
                TextColumn::make('status')->badge()->color($badge)->formatStateUsing(fn (string $state): string => match ($state) {
                    'open' => 'Our turn', 'waiting_on_customer' => 'Waiting on customer', default => 'Resolved'
                }),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody'),
                // The response target (§3): overdue in red, due within the hour in amber.
                TextColumn::make('respond_by')->label('Answer by')->placeholder('—')->sortable()
                    ->formatStateUsing(fn (Ticket $t): string => $t->respond_by === null ? '—' : ($t->respond_by->isPast() ? 'Overdue '.$t->respond_by->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE) : 'In '.now()->diffForHumans($t->respond_by, syntax: CarbonInterface::DIFF_ABSOLUTE)))
                    ->color(fn (Ticket $t): string => $t->respond_by === null ? 'gray' : ($t->respond_by->isPast() ? 'danger' : ($t->respond_by->lessThan(now()->addHour()) ? 'warning' : 'gray')))
                    ->description(fn (Ticket $t): ?string => $t->target_plan),
                TextColumn::make('last_message_at')->label('Last message')->since()->sortable()
                    ->description(fn (Ticket $t): string => $t->last_message_by === 'customer' ? 'from the customer' : 'from us'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['open' => 'Our turn', 'waiting_on_customer' => 'Waiting on customer', 'resolved' => 'Resolved'])->default('open'),
                SelectFilter::make('priority')->options(Ticket::PRIORITIES),
                SelectFilter::make('assigned')->label('Assigned to')->options(['mine' => 'Me', 'nobody' => 'Nobody'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'mine' => $query->where('assigned_to', auth('staff')->id()),
                        'nobody' => $query->whereNull('assigned_to'),
                        default => $query,
                    }),
                SelectFilter::make('category')->options(Ticket::CATEGORIES),
                SelectFilter::make('due')->label('Answer by')->options(['overdue' => 'Overdue', 'hour' => 'Within the hour'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'overdue' => $query->where('respond_by', '<', now()),
                        'hour' => $query->whereBetween('respond_by', [now(), now()->addHour()]),
                        default => $query,
                    }),
            ])
            ->recordActions([ViewAction::make()])
            ->recordUrl(fn (Ticket $t): string => self::getUrl('view', ['record' => $t]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ticket')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('organization.name')->label('Organization')
                    ->url(fn (Ticket $t): string => OrganizationResource::getUrl('view', ['record' => $t->organization_id])),
                TextEntry::make('category')->formatStateUsing(fn (string $state): string => Ticket::CATEGORIES[$state] ?? $state),
                TextEntry::make('priority')->badge()->formatStateUsing(fn (string $state): string => Ticket::PRIORITIES[$state] ?? $state),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STAFF_STATUSES[$state] ?? $state),
                TextEntry::make('resource_label')->label('About')->placeholder('—')
                    ->formatStateUsing(fn (?string $state, Ticket $t): string => $t->resource_type === 'machine' ? "Machine {$state}" : (string) $state),
                TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextEntry::make('created_at')->label('Opened')->dateTime('j M Y, H:i'),
                TextEntry::make('last_message_at')->label('Last message')->since(),
                TextEntry::make('number')->label('Number')->formatStateUsing(fn (Ticket $t): string => $t->reference()),
                TextEntry::make('respond_by')->label('Answer by')->placeholder('Not our turn')->dateTime('j M Y, H:i')
                    ->color(fn (Ticket $t): string => $t->respond_by?->isPast() ? 'danger' : 'gray'),
                TextEntry::make('target_plan')->label('Target')->placeholder('—')
                    ->formatStateUsing(fn (?string $state, Ticket $t): string => $t->target_minutes === null ? '—' : "{$state}: ".ResponseTargets::describe($t->target_minutes, $t->target_around_the_clock)),
                TextEntry::make('first_response_at')->label('First answer')->placeholder('Not yet')->dateTime('j M Y, H:i'),
            ]),
            Section::make('Conversation')->columnSpanFull()->schema([
                RepeatableEntry::make('conversation')->hiddenLabel()->state(fn (Ticket $t) => $t->conversation()->get())->schema([
                    TextEntry::make('author_name')->hiddenLabel()->weight('semibold')
                        ->formatStateUsing(fn (string $state, Message $m): string => $m->author_type === 'customer' ? "{$state} (customer)" : ($m->internal ? "{$state} · internal note" : "{$state} (support)"))
                        ->color(fn (Message $m): string => $m->internal ? 'warning' : ($m->author_type === 'customer' ? 'primary' : 'gray'))
                        ->helperText(fn (Message $m): string => $m->created_at->format('j M Y, H:i')),
                    TextEntry::make('body')->hiddenLabel()->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state)))),
                    TextEntry::make('files')->hiddenLabel()->visible(fn (Message $m): bool => $m->attachments->isNotEmpty())
                        ->state(fn (Message $m): HtmlString => new HtmlString($m->attachments->map(fn (Attachment $a): string => '<a class="underline" href="'.e(route('filament.admin.support.attachment', $a)).'">'.e($a->name).'</a>')->implode(' · '))),
                ]),
            ]),
        ]);
    }

    public static function staffName(): string
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff->name : 'staff';
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListTickets::route('/'), 'view' => Pages\ViewTicket::route('/{record}')];
    }
}
