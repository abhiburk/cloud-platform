<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\Extra;
use Modules\Support\Application\ResponseTargets;

/**
 * Support hours and response targets (docs/SUPPORT.md §3): how soon staff answer, per support plan (a support service
 * in the Marketplace) and priority; without a plan, the standard targets.
 *
 * @property-read Schema $form
 */
class ResponseTargetsPage extends Page
{
    use GatedByRole;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?string $navigationLabel = 'Response targets';

    protected static ?string $title = 'Response targets';

    protected static ?string $slug = 'support/response-targets';

    protected static ?int $navigationSort = 3;

    private const string STANDARD = 'standard';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $hours = ResponseTargets::hours();
        $hour = static fn (int $minutes): float => round($minutes / 60, 2);
        $this->form->fill([...$hours, 'targets' => DB::table('support_targets')->orderByRaw('extra_id IS NOT NULL')->get()->map(fn (object $t): array => [
            'plan' => $t->extra_id ?? self::STANDARD, 'normal' => $hour((int) $t->normal_minutes), 'high' => $hour((int) $t->high_minutes),
            'urgent' => $hour((int) $t->urgent_minutes), 'around_the_clock' => (bool) $t->around_the_clock])->all()]);
    }

    public function form(Schema $schema): Schema
    {
        $hours = fn (string $name, string $label): TextInput => TextInput::make($name)->label($label)->numeric()->minValue(0.25)->maxValue(720)->step(0.25)->suffix('hours')->required();

        return $schema->statePath('data')->components([
            Section::make('Support hours')->description('Targets in business hours count only these hours.')->columns(2)->schema([
                Select::make('timezone')->options(fn (): array => array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers()))->searchable()->required(),
                CheckboxList::make('open_days')->label('Open on')->columns(4)->required()
                    ->options([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday']),
                TimePicker::make('opens_at')->label('Opens')->seconds(false)->required(),
                TimePicker::make('closes_at')->label('Closes')->seconds(false)->required()->after('opens_at'),
            ]),
            Section::make('Targets')->description('How soon we answer each message from the customer. A plan is a support service in the Marketplace (group "support").')->schema([
                Repeater::make('targets')->hiddenLabel()->columns(5)->addActionLabel('Add a plan')->defaultItems(0)
                    ->schema([
                        Select::make('plan')->required()->distinct()->native(false)
                            ->options(fn (): array => [self::STANDARD => 'Standard (no plan)', ...Extra::query()->where('kind', Extra::SERVICE)->where('service_group', 'support')->orderBy('name')->pluck('name', 'id')->all()]),
                        $hours('normal', 'Low and normal'),
                        $hours('high', 'High'),
                        $hours('urgent', 'Urgent'),
                        Toggle::make('around_the_clock')->label('Around the clock')->inline(false)->helperText('Off: business hours only.'),
                    ]),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save targets')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        /** @var array{timezone: string, open_days: array<int, int|string>, opens_at: string, closes_at: string, targets: list<array{plan: string, normal: float|string, high: float|string, urgent: float|string, around_the_clock: bool}>} $state */
        $state = $this->form->getState();
        if (! in_array(self::STANDARD, array_column($state['targets'], 'plan'), true)) {
            throw ValidationException::withMessages(['data.targets' => 'Keep a Standard row: it is used when an organization has no plan.']);
        }
        $minutes = static fn (float|string $hours): int => max(1, (int) round((float) $hours * 60));
        DB::transaction(function () use ($state, $minutes): void {
            DB::table('support_settings')->where('id', 1)->update(['timezone' => $state['timezone'], 'open_days' => json_encode(array_values(array_map('intval', $state['open_days']))),
                'opens_at' => substr($state['opens_at'], 0, 5), 'closes_at' => substr($state['closes_at'], 0, 5), 'updated_at' => now()]);
            DB::table('support_targets')->delete();
            foreach ($state['targets'] as $t) {
                DB::table('support_targets')->insert(['id' => (string) Str::uuid7(), 'extra_id' => $t['plan'] === self::STANDARD ? null : $t['plan'],
                    'normal_minutes' => $minutes($t['normal']), 'high_minutes' => $minutes($t['high']), 'urgent_minutes' => $minutes($t['urgent']),
                    'around_the_clock' => (bool) $t['around_the_clock'], 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        Notification::make()->success()->title('Saved')->body('New messages use these targets; tickets already waiting keep theirs.')->send();
    }
}
