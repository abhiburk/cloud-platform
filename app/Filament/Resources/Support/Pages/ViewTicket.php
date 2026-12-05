<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Support\TicketResource;
use App\Models\Staff;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Modules\Support\Application\StaffDesk;
use Modules\Support\Application\Tickets;
use Modules\Support\Domain\SavedReply;
use Modules\Support\Domain\Ticket;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** A ticket for staff: the conversation (internal notes too), and reply, note, assign, change status or priority. */
class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    public function getTitle(): string
    {
        return "{$this->ticket()->reference()} · {$this->ticket()->subject}";
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('reply')->label('Reply')->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->fillForm(['then' => 'waiting_on_customer'])
                ->schema([
                    Select::make('saved')->label('Start from a saved reply')->placeholder('None')->live()
                        ->options(fn (): array => SavedReply::query()->orderBy('title')->pluck('title', 'id')->all())
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            $saved = $state === null ? null : SavedReply::query()->find($state);
                            if ($saved !== null) {
                                $set('body', StaffDesk::savedReply($saved, $this->ticket()));
                            }
                        }),
                    // Markdown (bold, lists, links, code): the customer sees it formatted; HTML is removed.
                    MarkdownEditor::make('body')->label('Reply to the customer')->required()->maxLength(10000)->toolbarButtons(['bold', 'italic', 'link', 'bulletList', 'orderedList', 'codeBlock', 'blockquote', 'undo', 'redo']),
                    $this->files(),
                    Select::make('then')->label('Then')->required()->native(false)
                        ->options(['waiting_on_customer' => 'Wait for the customer', 'resolved' => 'Mark as resolved', 'open' => 'Keep it with us']),
                ])
                ->action(function (array $data, StaffDesk $desk): void {
                    $desk->reply($this->ticket(), $this->staff(), (string) $data['body'], $this->uploaded($data), (string) $data['then']);
                    Notification::make()->success()->title('Reply sent')->send();
                }),
            Action::make('note')->label('Internal note')->icon(Heroicon::OutlinedLockClosed)->color('gray')
                ->modalDescription('Only staff see it: never the customer.')
                ->schema([Textarea::make('body')->label('Note')->required()->rows(5)->maxLength(10000), $this->files()])
                ->action(function (array $data, StaffDesk $desk): void {
                    $desk->note($this->ticket(), $this->staff(), (string) $data['body'], $this->uploaded($data));
                    Notification::make()->success()->title('Note added')->send();
                }),
            Action::make('assign')->label('Assign')->icon(Heroicon::OutlinedUserCircle)->color('gray')
                ->fillForm(fn (): array => ['assigned_to' => $this->ticket()->assigned_to])
                ->schema([Select::make('assigned_to')->label('Assign to')->placeholder('Nobody')
                    ->options(fn (): array => Staff::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())])
                ->action(function (array $data, StaffDesk $desk): void {
                    $desk->assign($this->ticket(), ($data['assigned_to'] ?? null) ?: null);
                    Notification::make()->success()->title('Assigned')->send();
                }),
            Action::make('update')->label('Status & priority')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                ->fillForm(fn (): array => ['status' => $this->ticket()->status, 'priority' => $this->ticket()->priority])
                ->schema([
                    Select::make('status')->options(['open' => 'Our turn', 'waiting_on_customer' => 'Waiting on customer', 'resolved' => 'Resolved'])->required()->native(false),
                    Select::make('priority')->options(Ticket::PRIORITIES)->required()->native(false),
                ])
                ->action(function (array $data, StaffDesk $desk): void {
                    $desk->update($this->ticket(), ['status' => (string) $data['status'], 'priority' => (string) $data['priority']]);
                    Notification::make()->success()->title('Saved')->send();
                }),
        ];
    }

    /** Files go straight to the ticket's private folder; their names are kept to show the customer. */
    private function files(): FileUpload
    {
        return FileUpload::make('files')->label('Files')->multiple()->maxFiles(5)->maxSize(10240)->disk(Tickets::DISK)
            ->directory(fn (): string => "support/{$this->ticket()->id}")->visibility('private')->storeFileNamesIn('file_names')
            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain', 'text/csv', 'application/json', 'application/zip']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string> stored path → original name
     */
    private function uploaded(array $data): array
    {
        $names = (array) ($data['file_names'] ?? []);
        $files = [];
        foreach ((array) ($data['files'] ?? []) as $path) {
            if (is_string($path)) {
                $files[$path] = is_string($names[$path] ?? null) ? $names[$path] : basename($path);
            }
        }

        return $files;
    }

    private function ticket(): Ticket
    {
        $record = $this->getRecord();

        return $record instanceof Ticket ? $record : throw new AccessDeniedHttpException;
    }

    private function staff(): Staff
    {
        $staff = auth('staff')->user();

        return $staff instanceof Staff ? $staff : throw new AccessDeniedHttpException;
    }
}
