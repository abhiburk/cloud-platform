<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Modules\Billing\Application\BillingAlerts;

/** The customer emails staff can reword in Settings → Email templates (docs/ADMIN_PLAN.md §7.6), with sample values. */
final class EmailCatalog
{
    /** @var array<string, array{0: string, 1: string, 2?: array<string, string>}> key => [name, when it is sent, extra variables with samples] */
    private const array EMAILS = [
        'machine.ready' => ['Machine ready', 'A new machine is running.', ['machine' => 'web-01', 'ip' => '203.0.113.10']],
        'machine.resized' => ['Machine resized', 'A resize finished.', ['machine' => 'web-01', 'size' => 'Standard']],
        'machine.failed' => ['Machine action failed', 'Creating or changing a machine failed.', ['machine' => 'web-01', 'error' => 'The cloud reported an error.']],
        'machine.addon' => ['Machine add-on update', 'An add-on was set up or could not be.'],
        'volume.notice' => ['Volume update', 'A volume finished something, or failed.'],
        'network.delete_failed' => ['Network not deleted', 'Deleting a network failed.'],
        'support.update' => ['Support ticket update', 'The team replied to a ticket, or solved it.', ['ticket' => 'T-1042', 'ticket_subject' => 'Cannot reach my machine']],
        'quota.near_limit' => ['Near a limit', 'An organization uses most of one of its limits.'],
        'quota.request_answered' => ['Limit request answered', 'Staff approved or declined a request for higher limits.'],
        'order.one_time' => ['One-time service update', 'A one-time service was done or cancelled.'],
        'order.account_service' => ['Account service update', 'An account service started or ended.'],
        'team.role_changed' => ['Role changed', 'Someone\'s role in an organization changed.'],
        'team.member_joined' => ['Member joined', 'Someone joined an organization.'],
        'billing.trial_ending' => ['Trial credit ends soon', 'An organization\'s trial credit is about to end.'],
        'billing.renewal_reminder' => ['Terms renew soon', 'Fixed terms renew in a few days.'],
        'closure.scheduled' => ['Closure scheduled', 'An organization will close.'],
        'closure.scheduled_owner' => ['Closure scheduled (owner)', 'The owner, when the organization will close.'],
        'closure.cancelled' => ['Closure cancelled', 'An organization stays open.'],
        'closure.not_closed' => ['Closure stopped', 'An organization could not be closed.'],
        'closure.closed' => ['Organization closed', 'An organization is closed.'],
        'security.notice' => ['Security notice', 'Sign-ins, passwords, passkeys and two-factor changes.'],
        'security.email_changed' => ['Sign-in email changed', 'The old address hears the email was changed.'],
        'account.deleted' => ['Account deleted', 'Someone deleted their account.'],
    ];

    /** @return array<string, array{name: string, when: string, variables: array<string, string>}> every email, billing alerts one per CloudBill event */
    public static function all(): array
    {
        $standard = ['subject' => 'Your new machine is ready', 'body' => 'The built-in text of this email.', 'name' => 'Asha', 'organization' => 'Globex', 'link' => 'https://portal.example.com/virtual-machines'];
        $emails = [];
        foreach (self::EMAILS as $key => $e) {
            $emails[$key] = ['name' => $e[0], 'when' => $e[1], 'variables' => [...$standard, ...($e[2] ?? [])]];
        }
        foreach (BillingAlerts::EVENTS as $event) {
            $emails['billing.'.str_replace('.', '_', $event)] = ['name' => 'Billing: '.str_replace(['.', '_'], [' ', ' '], $event), 'when' => "CloudBill sent {$event}.", 'variables' => [...$standard, 'event' => $event]];
        }

        return $emails;
    }
}
