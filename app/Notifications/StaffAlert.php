<?php

declare(strict_types=1);

namespace App\Notifications;

use Filament\Actions\Action;
use Filament\Notifications\Notification as AdminNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;

/** Something the operations team should know (docs/ADMIN_PLAN.md §7.7): in the admin's bell and by email. */
final class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  'danger'|'warning'|'success'|'info'  $level */
    public function __construct(public readonly string $title, public readonly string $body, public readonly string $url, public readonly string $level = 'warning', public readonly bool $byEmail = true) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->byEmail ? ['database', 'mail'] : ['database'];
    }

    /** @return array<string, mixed> Filament's database notification, shown in the admin's bell */
    public function toDatabase(object $notifiable): array
    {
        return AdminNotice::make()->title($this->title)->body($this->body)->status($this->level)
            ->actions([Action::make('open')->label('Open')->url($this->url)->markAsRead()])->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return EmailTemplates::mail('staff.alert', ['subject' => $this->title, 'body' => $this->body,
            'name' => $notifiable instanceof Model ? (string) ($notifiable->getAttributes()['name'] ?? '') : ''], ['Open in the admin', $this->url]);
    }
}
