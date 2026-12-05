<?php

declare(strict_types=1);

namespace App\Filament\Resources\Announcements;

use App\Models\Staff;
use App\Models\StaffRole;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Modules\Catalog\Domain\Region;
use Modules\Notifications\Application\Announcements;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\Announcement;
use Modules\Organizations\Domain\Organization;

/**
 * Customers → Announcements (docs/PLATFORM_SETTINGS_PLAN.md §7): planned maintenance, incidents and news for
 * customers, scheduled with a banner, inbox and email. Admins and operations publish; support drafts; finance doesn't
 * see it. Changing a published one can tell everyone it reached; cancelling tells them too.
 */
class AnnouncementResource extends Resource
{
    protected static ?string $model = Announcement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 3;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Tell customers about planned maintenance, incidents and news: a banner in the portal, an inbox entry and an email, to everyone or to customers in some regions or organizations.';

    public static function canAccess(): bool
    {
        return self::staff()?->role !== StaffRole::Finance && self::staff() !== null;
    }

    /** Publishing, cancelling and changing a published one: admins and operations. */
    public static function canPublish(): bool
    {
        return in_array(self::staff()?->role, [StaffRole::Admin, StaffRole::Operations], true);
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Announcement && $record->status !== 'cancelled' && ($record->status === 'draft' || self::canPublish()) && now()->lt($record->ends_at);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof Announcement && $record->status === 'draft';
    }

    public static function form(Schema $schema): Schema
    {
        // One column: each section spans the form (the modal's default two columns squeezed them side by side).
        return $schema->columns(1)->components([
            Section::make('What')->columns(2)->schema([
                Select::make('kind')->options(Announcement::KINDS)->default('maintenance')->required()->native(false),
                TextInput::make('title')->required()->maxLength(160)->placeholder('Network maintenance in Mumbai'),
                RichEditor::make('message')->required()->columnSpanFull()->toolbarButtons([['bold', 'italic', 'link'], ['bulletList', 'orderedList'], ['undo', 'redo']])
                    ->helperText('What happens, what customers will notice, and whether they need to do anything.'),
            ]),
            Section::make('When')->columns(3)->schema([
                DateTimePicker::make('starts_at')->label('Starts')->required()->seconds(false)->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, callable $set, Get $get) => $get('show_from') ? null : $set('show_from', $state === null ? null : CarbonImmutable::parse($state)->subDays(3)->format('Y-m-d H:i'))),
                DateTimePicker::make('ends_at')->label('Ends')->required()->seconds(false)->after('starts_at'),
                DateTimePicker::make('show_from')->label('Banner shows from')->required()->seconds(false)->beforeOrEqual('starts_at')
                    ->helperText('Usually a few days before it starts.'),
            ])->description('In your time zone ('.config('app.timezone').'). Customers see times in their own.'),
            Section::make('Who and how')->columns(2)->schema([
                Select::make('audience')->columnSpanFull()->options(['all' => 'Every customer', 'regions' => 'Customers with resources in some regions', 'organizations' => 'Some organizations'])
                    ->default('all')->required()->live()->native(false),
                Select::make('region_ids')->label('Regions')->multiple()->columnSpanFull()->options(fn (): array => Region::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => $get('audience') === 'regions')->required(fn (Get $get): bool => $get('audience') === 'regions'),
                Select::make('organization_ids')->label('Organizations')->multiple()->searchable()->columnSpanFull()
                    ->getSearchResultsUsing(fn (string $search): array => Organization::query()->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')->limit(20)->pluck('name', 'id')->all())
                    ->getOptionLabelsUsing(fn (array $values): array => Organization::query()->whereIn('id', $values)->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => $get('audience') === 'organizations')->required(fn (Get $get): bool => $get('audience') === 'organizations'),
                Grid::make(3)->columnSpanFull()->schema([
                    Toggle::make('banner')->label('Banner in the portal')->default(true),
                    Toggle::make('inbox')->label('Inbox entry')->default(true),
                    Toggle::make('email')->label('Email')->default(true)->live(),
                ]),
                Toggle::make('notify_change')->label('Tell everyone it reached about this change (inbox and email)')->default(true)->columnSpanFull()
                    ->visible(fn (?Announcement $record): bool => $record?->status === 'published'),
                Select::make('remind_hours')->label('Reminder email')->options([1 => '1 hour before', 6 => '6 hours before', 24 => '24 hours before', 48 => '2 days before'])
                    ->placeholder('No reminder')->default(24)->visible(fn (Get $get): bool => (bool) $get('email')),
            ])->description('Service notices: they reach people even if they turned off other emails.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('title')->weight('semibold')->searchable()->description(fn (Announcement $a): string => $a->kindLabel()),
                TextColumn::make('starts_at')->label('When')->formatStateUsing(fn (Announcement $a): string => Announcements::window($a, config('app.timezone')))->sortable(),
                TextColumn::make('audience')->label('Who')->formatStateUsing(fn (Announcement $a): string => match ($a->audience) {
                    'regions' => count($a->region_ids).' '.str('region')->plural(count($a->region_ids)),
                    'organizations' => count($a->organization_ids).' '.str('organization')->plural(count($a->organization_ids)),
                    default => 'Everyone',
                }),
                TextColumn::make('state')->label('Status')->badge()->state(fn (Announcement $a): string => $a->state())
                    ->color(fn (string $state): string => match ($state) {
                        'In progress' => 'warning', 'Scheduled' => 'info', 'Cancelled' => 'danger', default => 'gray'
                    }),
                TextColumn::make('reached')->label('Reached')->state(fn (Announcement $a): string => $a->status === 'draft' ? '—'
                    : DB::table('announcement_deliveries')->where('announcement_id', $a->id)->distinct()->count('user_id').' people'),
            ])
            ->filters([SelectFilter::make('kind')->options(Announcement::KINDS), SelectFilter::make('status')->options(['draft' => 'Draft', 'published' => 'Published', 'cancelled' => 'Cancelled'])])
            ->recordActions([
                EditAction::make()->modalWidth('4xl')
                    ->using(function (Announcement $record, array $data): Announcement {
                        $notify = (bool) ($data['notify_change'] ?? false);
                        unset($data['notify_change']);
                        $record->fill($data);
                        $material = $record->isDirty(['title', 'message', 'starts_at', 'ends_at', 'kind']);
                        $record->save();
                        if ($record->status === 'published' && $material && $notify) {
                            app(Announcements::class)->changed($record);
                        }

                        return $record;
                    }),
                ActionGroup::make([

                    Action::make('publish')->label('Publish')->icon('heroicon-o-paper-airplane')->color('primary')->requiresConfirmation()
                        ->visible(fn (Announcement $a): bool => $a->status === 'draft' && self::canPublish() && now()->lt($a->ends_at))
                        ->modalDescription(fn (Announcement $a): string => 'It goes to '.app(Announcements::class)->recipients($a)->count().' people now'
                            .($a->email ? ' by email'.($a->inbox ? ' and in their inbox' : '') : ($a->inbox ? ' in their inbox' : '')).($a->banner ? ', and the banner shows from '.$a->show_from->format('j M, H:i') : '').'.')
                        ->action(function (Announcement $a): void {
                            app(Announcements::class)->publish($a);
                            Notification::make()->success()->title('Published')->send();
                        }),
                    Action::make('preview')->label('Preview')->icon('heroicon-o-eye')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                        ->modalContent(fn (Announcement $a): HtmlString => self::preview($a)),
                    Action::make('cancel')->label('Cancel')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                        ->visible(fn (Announcement $a): bool => $a->status === 'published' && self::canPublish() && now()->lt($a->ends_at))
                        ->modalDescription('The banner goes away and everyone it reached is told it\'s cancelled.')
                        ->action(function (Announcement $a): void {
                            app(Announcements::class)->cancel($a);
                            Notification::make()->success()->title('Cancelled')->send();
                        }),
                    DeleteAction::make(),
                ])->tooltip('More actions'),
            ]);
    }

    /** The email as people get it (with the staff member's own time zone). */
    public static function preview(Announcement $announcement): HtmlString
    {
        $mail = EmailTemplates::mail('announcement.published', ['name' => self::staff()->name ?? '', 'title' => $announcement->title,
            'kind' => $announcement->kindLabel(), 'when' => Announcements::window($announcement, config('app.timezone')), 'message' => Announcements::html($announcement)]);

        return new HtmlString('<p style="margin:0 0 .75rem;font-size:.875rem"><strong>Subject:</strong> '.e($mail->subject).'</p>'
            .'<iframe title="Email preview" sandbox srcdoc="'.e((string) $mail->render()).'" style="width:100%;height:32rem;border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;background:#fff"></iframe>');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageAnnouncements::route('/')];
    }

    private static function staff(): ?Staff
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff : null;
    }
}
