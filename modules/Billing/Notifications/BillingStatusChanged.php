<?php

declare(strict_types=1);

namespace Modules\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Site\Domain\Brand;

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
        $brand = Brand::current()->name;
        $portal = rtrim((string) config('app.frontend_url'), '/');

        return $this->status === 'ready'
            ? (new MailMessage)->subject("{$this->organization} is ready on {$brand}")
                ->line("Billing for {$this->organization} is set up. You can create machines now.")
                ->action('Go to your dashboard', $portal.'/')
            : (new MailMessage)->subject("Pay later isn't available for {$this->organization}")
                ->line("We can't offer pay later by invoice to {$this->organization} at the moment.")
                ->line('You can still start right away with a prepaid wallet.')
                ->action('Choose prepaid', $portal.'/onboarding');
    }
}
