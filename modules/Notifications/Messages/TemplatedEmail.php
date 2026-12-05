<?php

declare(strict_types=1);

namespace Modules\Notifications\Messages;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;

/** An email only (no inbox entry) from a template (docs/PLATFORM_SETTINGS_PLAN.md §2), e.g. the welcome email. */
final class TemplatedEmail extends Notification
{
    /**
     * @param  array<string, string|int|float|null>  $vars
     * @param  array{0: string, 1: string}|null  $button
     */
    public function __construct(public readonly string $template, public readonly array $vars, public readonly ?array $button = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return EmailTemplates::mail($this->template, $this->vars, $this->button);
    }
}
