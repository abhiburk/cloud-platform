<?php

declare(strict_types=1);

namespace Modules\Notifications\Messages;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Domain\Category;
use Modules\Site\Domain\Brand;

/**
 * One notification: the inbox entry and, when the person's settings allow, an email with the same words. Sent only
 * through `Notifier`, which decides the channels.
 */
final class PortalMessage extends Notification
{
    /** @var list<string> */
    public array $channels = [];

    /**
     * @param  string|null  $link  a portal path, e.g. /virtual-machines/{id}
     * @param  'info'|'success'|'warning'|'danger'  $level
     * @param  bool  $email  false when someone else already emails it (CloudBill sends invoices and receipts)
     * @param  array{0: string, 1: string}|null  $emailAction  [label, portal path] of the email's button instead of opening `link`
     *                                                         (e.g. a one-click signed link that must not sit in the inbox)
     */
    public function __construct(
        public readonly Category $category,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $link = null,
        public readonly string $level = 'info',
        public readonly ?string $organizationId = null,
        public readonly bool $email = true,
        public readonly ?array $emailAction = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['organization_id' => $this->organizationId, 'category' => $this->category->value, 'title' => $this->title, 'body' => $this->body,
            'link' => $this->link, 'level' => $this->level];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $portal = rtrim((string) config('app.frontend_url'), '/');
        $mail = (new MailMessage)->subject($this->title)->line($this->body);
        if ($this->emailAction !== null) {
            $mail->action($this->emailAction[0], $portal.$this->emailAction[1]);
        } elseif ($this->link !== null) {
            $mail->action('Open in '.Brand::current()->name, $portal.$this->link);
        }

        return $this->category === Category::Security
            ? $mail->line("If this wasn't you, change your password now and contact support.")
            : $mail->line("Choose which emails you get in Account settings → Notifications: {$portal}/account/notifications");
    }
}
