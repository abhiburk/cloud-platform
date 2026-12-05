<?php

declare(strict_types=1);

namespace Modules\Notifications\Messages;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\Category;
use Modules\Organizations\Domain\Organization;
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
     * @param  array<string, string|int|float|Htmlable|null>  $vars  this email's own variables (subject, body, name, organization and link are always there)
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
        /** The email's template (Settings → Email templates), and its own variables. */
        public readonly string $template = 'general.notice',
        public readonly array $vars = [],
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
        $organization = $this->organizationId === null ? '' : (string) Organization::query()->whereKey($this->organizationId)->value('name');
        $button = $this->emailAction !== null ? [$this->emailAction[0], $portal.$this->emailAction[1]]
            : ($this->link !== null ? ['Open in '.Brand::current()->name, $portal.$this->link] : null);
        $why = $this->category === Category::Security ? null
            : ($organization !== '' ? "You got this email because of activity in {$organization}." : 'You got this email because of activity in your account.')
              ." Choose which emails you get in Account settings → Notifications: {$portal}/account/notifications";

        // The template's wording (staff's, else the default), docs/PLATFORM_SETTINGS_PLAN.md §2.
        return EmailTemplates::mail($this->template, [...$this->vars, 'subject' => $this->title, 'body' => $this->body,
            'name' => $notifiable instanceof Model ? (string) ($notifiable->getAttributes()['name'] ?? '') : '',
            'organization' => $organization, 'link' => $this->link === null ? $portal : $portal.$this->link], $button, $why);
    }
}
