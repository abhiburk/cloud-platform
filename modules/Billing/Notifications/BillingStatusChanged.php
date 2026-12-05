<?php

declare(strict_types=1);

namespace Modules\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Application\EmailTemplates;

/**
 * CloudBill changed the account's readiness in a way the customer waits for: ready for service (after a top-up, a saved
 * card or a review), or pay later not approved. CloudBill's own emails cover payments, receipts and invoices.
 */
final class BillingStatusChanged extends Notification
{
    use Queueable;

    /** @param  'ready'|'postpaid_rejected'  $status */
    public function __construct(private readonly string $status, private readonly string $organization) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $portal = rtrim((string) config('app.frontend_url'), '/');
        $vars = ['organization' => $this->organization, 'name' => $notifiable instanceof Model ? (string) ($notifiable->getAttributes()['name'] ?? '') : ''];

        return $this->status === 'ready'
            ? EmailTemplates::mail('billing.ready', $vars, ['Go to your dashboard', $portal.'/'])
            : EmailTemplates::mail('billing.postpaid_unavailable', $vars, ['Choose prepaid', $portal.'/onboarding']);
    }
}
