<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\EmailCatalog;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Messages\PortalMessage;

/**
 * Settings → Email templates (docs/ADMIN_PLAN.md §7.6): every customer email, and staff's own subject and text for it
 * with {{variables}}, previewed as the customer gets it. The built-in text is sent while no template is enabled.
 */
class EmailTemplatesPage extends Page implements HasTable
{
    use GatedByRole;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Email templates';

    protected static ?string $title = 'Email templates';

    protected static ?string $slug = 'email-templates';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.email-templates';

    public function getSubheading(): string
    {
        return 'The emails customers get. Write your own subject and text for any of them with {{variables}}; the built-in text is sent otherwise.';
    }

    public function table(Table $table): Table
    {
        return $table->records(fn (): array => $this->rows())->paginated(false)->searchable(false)
            ->columns([
                TextColumn::make('name')->label('Email')->weight('semibold')->description(fn (array $record): string => $record['when']),
                TextColumn::make('key')->label('Key')->fontFamily('mono')->color('gray'),
                TextColumn::make('status')->label('Text')->badge()->color(fn (string $state): string => $state === 'Your own' ? 'success' : 'gray'),
            ])
            ->recordActions([$this->edit(), $this->preview()]);
    }

    /** @return array<string, array<string, string>> */
    private function rows(): array
    {
        $saved = EmailTemplate::query()->get()->keyBy('key');
        $rows = [];
        foreach (EmailCatalog::all() as $key => $email) {
            $rows[$key] = ['key' => $key, 'name' => $email['name'], 'when' => $email['when'], 'status' => ($saved[$key]->is_enabled ?? false) ? 'Your own' : 'Built-in'];
        }

        return $rows;
    }

    private function edit(): Action
    {
        return Action::make('edit')->label('Edit')->icon('heroicon-o-pencil-square')->slideOver()
            ->modalHeading(fn (array $record): string => $record['name'])
            ->modalDescription(fn (array $record): string => 'Variables: '.implode(', ', array_map(static fn (string $v): string => '{{'.$v.'}}', array_keys(EmailCatalog::all()[$record['key']]['variables'])))
                .'. {{body}} is the built-in text, so you can add to it instead of replacing it. Separate paragraphs with a blank line.')
            ->fillForm(fn (array $record): array => ($t = EmailTemplate::query()->whereKey($record['key'])->first()) === null
                ? ['subject' => '{{subject}}', 'body' => "Hello {{name}},\n\n{{body}}", 'is_enabled' => false]
                : ['subject' => $t->subject, 'body' => $t->body, 'is_enabled' => $t->is_enabled])
            ->schema([
                TextInput::make('subject')->required()->maxLength(200),
                Textarea::make('body')->label('Text')->required()->rows(10)->maxLength(5000),
                Toggle::make('is_enabled')->label('Send this instead of the built-in text'),
            ])
            ->action(function (array $record, array $data): void {
                EmailTemplate::query()->updateOrCreate(['key' => $record['key']], ['subject' => $data['subject'], 'body' => $data['body'], 'is_enabled' => (bool) $data['is_enabled']]);
                Notification::make()->success()->title($data['is_enabled'] ? 'Saved: customers get your text' : 'Saved, not in use yet')->send();
            });
    }

    private function preview(): Action
    {
        return Action::make('preview')->label('Preview')->icon('heroicon-o-eye')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
            ->modalHeading(fn (array $record): string => 'Preview: '.$record['name'])
            ->modalContent(fn (array $record): HtmlString => $this->previewHtml($record['key']));
    }

    /** The email as a customer gets it: staff's enabled text, else the built-in text (here the sample subject and body). */
    public function previewHtml(string $key): HtmlString
    {
        $vars = EmailCatalog::all()[$key]['variables'];
        $template = EmailTemplate::query()->whereKey($key)->first();
        $staff = auth('staff')->user();
        $message = new PortalMessage(Category::Resources, $vars['subject'], $vars['body'], '/', 'info', null, template: $template?->is_enabled ? $key : null, vars: $vars);
        $mail = $message->toMail($staff instanceof Staff ? $staff : new Staff);

        return new HtmlString('<p style="margin:0 0 .75rem;font-size:.875rem"><strong>Subject:</strong> '.e($mail->subject).'</p>'
            .'<iframe title="Email preview" sandbox srcdoc="'.e((string) $mail->render()).'" style="width:100%;height:32rem;border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;background:#fff"></iframe>');
    }
}
