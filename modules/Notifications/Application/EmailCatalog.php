<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Modules\Notifications\Domain\EmailTemplate;

/**
 * Every customer email, with its default subject and text (docs/ADMIN_PLAN.md §7.6). Senders name their email by key
 * and pass its variables; every email has name, organization, link, brand, subject and body (the sender's own
 * sentence, with amounts and dates filled in). Tenants reword any email in Settings → Email templates; "Reset to
 * default" brings this text back. Emails marked coming are ready for features not built yet.
 */
final class EmailCatalog
{
    /** Standard variables with sample values (for the preview). */
    public const array STANDARD = ['name' => 'Asha', 'organization' => 'Globex', 'brand' => 'Jeev Cloud', 'link' => 'https://portal.example.com/',
        'subject' => 'Something happened', 'body' => 'The sentence the portal writes for this event, with its amounts and dates.'];

    /** CloudBill events the portal emails about (kept in step with Billing's BillingAlerts::EVENTS by a test). */
    public const array BILLING_EVENTS = [
        'wallet.balance_low' => ['Wallet running low', 'Add funds now so your resources keep running without a break.'],
        'wallet.exhausted' => ['Wallet empty', 'Add funds now: if the balance stays unpaid, your account will be restricted.'],
        'wallet.updated' => ['Wallet updated', 'You can see every top-up and charge in Billing → Wallet.'],
        'payment.failed' => ['Payment failed', 'Try again, or pay with another card or method from Billing → Payments.'],
        'payment.succeeded' => ['Payment received', 'Thank you. The receipt is in Billing → Payments.'],
        'payment_method.setup_failed' => ['Card not saved', 'Please try adding the card again, or use another one.'],
        'payment_method.setup_succeeded' => ['Card saved', 'It will be used for automatic payments.'],
        'invoice.finalized' => ['Invoice issued', 'You can download the invoice from Billing → Invoices.'],
        'billing_account.suspended' => ['Account suspended', 'Pay what is due or add funds to continue.'],
        'billing_account.readiness_changed' => ['Account readiness changed', 'Open the portal to see what is needed.'],
        'billing_account.postpaid_approved' => ['Pay-later approved', 'You are now billed monthly by invoice.'],
        'billing_account.postpaid_rejected' => ['Pay-later not approved', 'You can keep using the prepaid wallet.'],
        'billing_account.budget_threshold_reached' => ['Budget alert', 'Review your usage in Billing → Spend.'],
        'customer.verification_changed' => ['Identity check update', 'Open the portal to see the result.'],
        'dunning.reminder_sent' => ['Payment reminder', 'Pay from Billing → Invoices to keep your account in good standing.'],
        'enforcement.action_requested' => ['Account status changed', 'Open Billing to see what is due and how to restore full access.'],
        'promotional_credit.granted' => ['Credit added', 'Charges use this credit before your wallet.'],
        'promotional_credit.exhausted' => ['Trial credit used up', 'Add funds to keep things running.'],
        'promotional_credit.expired' => ['Trial ended', 'Add funds to keep things running.'],
    ];

    /**
     * key => [category, name, when it is sent, default subject, default text, own variables with samples, live (false: coming)]
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: array<string, string>, 6?: bool}>
     */
    private const array EMAILS = [
        'machine.ready' => ['Machines', 'Machine ready', 'A new machine is running.', 'Your machine {{machine}} is ready',
            "Hello {{name}},\n\nYour new machine {{machine}} is up and running. {{body}}\n\nOpen it in the portal to connect, watch its metrics or change its settings.",
            ['machine' => 'web-01', 'ip' => '203.0.113.10']],
        'machine.resized' => ['Machines', 'Machine resized', 'A resize finished.', '{{machine}} is now {{size}}',
            "Hello {{name}},\n\n{{machine}} was resized to {{size}}. It is stopped so the change can take effect: start it from the portal when you are ready.",
            ['machine' => 'web-01', 'size' => 'Standard']],
        'machine.failed' => ['Machines', 'Machine action failed', 'Creating or changing a machine failed.', 'Something went wrong with {{machine}}',
            "Hello {{name}},\n\n{{subject}}: {{error}}\n\nNothing was charged for the part that failed. Try again, or reply to this email and our team will look into it.",
            ['machine' => 'web-01', 'error' => 'The cloud reported an error.']],
        'machine.addon' => ['Machines', 'Machine add-on update', 'An add-on was set up, or could not be.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'volume.notice' => ['Storage', 'Volume update', 'A volume finished something, or failed.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nYou can see all your volumes in Compute → Volumes."],
        'network.delete_failed' => ['Networking', 'Network not deleted', 'Deleting a network failed.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nTry again from the portal. If it keeps failing, contact support."],
        'support.update' => ['Support', 'Support ticket update', 'The team replied to a ticket, or solved it.', '[{{ticket}}] {{ticket_subject}}',
            "Hello {{name}},\n\n{{body}}\n\nReply from the portal to continue the conversation on ticket {{ticket}}.", ['ticket' => 'T-1042', 'ticket_subject' => 'Cannot reach my machine']],
        'quota.near_limit' => ['Limits', 'Near a limit', 'An organization uses most of one of its limits.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nYou can ask for higher limits from Organization → Limits."],
        'quota.request_answered' => ['Limits', 'Limit request answered', 'Staff approved or declined a request for higher limits.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'order.one_time' => ['Orders', 'One-time service update', 'A one-time service was done or cancelled.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'order.account_service' => ['Orders', 'Account service update', 'An account service started or ended.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'team.role_changed' => ['Team', 'Role changed', 'Someone\'s role in an organization changed.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nWhat you can see and do in {{organization}} follows your new role."],
        'team.member_joined' => ['Team', 'Member joined', 'Someone joined an organization.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nOwners and admins manage members in Organization → Team."],
        'billing.trial_ending' => ['Billing', 'Trial credit ends soon', 'An organization\'s trial credit is about to end.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nAdd funds before it ends so nothing stops."],
        'billing.renewal_reminder' => ['Billing', 'Terms renew soon', 'Fixed terms renew in a few days.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nTo change how something is billed, open it in the portal and choose Change billing before it renews."],
        'closure.scheduled' => ['Account', 'Closure scheduled', 'An organization will close.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'closure.scheduled_owner' => ['Account', 'Closure scheduled (owner)', 'The owner, when the organization will close.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nChanged your mind? Cancel the closing with the button below."],
        'closure.cancelled' => ['Account', 'Closure cancelled', 'An organization stays open.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'closure.not_closed' => ['Account', 'Closure stopped', 'An organization could not be closed.', '{{subject}}', "Hello {{name}},\n\n{{body}}"],
        'closure.closed' => ['Account', 'Organization closed', 'An organization is closed.', '{{subject}}', "Hello {{name}},\n\n{{body}}\n\nThank you for using {{brand}}."],
        'security.notice' => ['Security', 'Security notice', 'Sign-ins, passwords, passkeys and two-factor changes.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nIf this wasn't you, change your password now and contact support."],
        'security.email_changed' => ['Security', 'Sign-in email changed', 'The old address hears the email was changed.', 'Your sign-in email was changed',
            "Hello {{name}},\n\n{{body}}\n\nIf you didn't make this change, contact support right away."],
        'account.deleted' => ['Account', 'Account deleted', 'Someone deleted their account.', 'Your {{brand}} account was deleted', "Hello {{name}},\n\n{{body}}\n\nWe're sorry to see you go."],
        // Ready for features still to come: sent once the feature ships.
        'vpc.ready' => ['Networking', 'VPC ready', 'A new VPC is ready.', 'Your VPC {{vpc}} is ready',
            "Hello {{name}},\n\nYour VPC {{vpc}} ({{cidr}}) is ready. Add tiers to it for your machines, then set its network ACLs.", ['vpc' => 'prod-vpc', 'cidr' => '10.10.0.0/16']],
        'vpc.tier_ready' => ['Networking', 'VPC tier ready', 'A tier was added to a VPC.', 'Tier {{tier}} is ready in {{vpc}}',
            "Hello {{name}},\n\nThe tier {{tier}} ({{cidr}}) is ready in {{vpc}}. Machines you create in it get addresses from this range.", ['vpc' => 'prod-vpc', 'tier' => 'web', 'cidr' => '10.10.1.0/24']],
        'backup.completed' => ['Storage', 'Backup completed', 'A scheduled backup finished.', 'Backup of {{machine}} completed',
            "Hello {{name}},\n\nThe {{plan}} backup of {{machine}} finished at {{time}}. You can restore it from the machine's Backups tab.", ['machine' => 'web-01', 'plan' => 'Daily', 'time' => '02:00'], false],
        'backup.failed' => ['Storage', 'Backup failed', 'A scheduled backup failed.', 'Backup of {{machine}} failed',
            "Hello {{name}},\n\nThe {{plan}} backup of {{machine}} could not be completed: {{error}}\n\nThe next backup will run as scheduled. Contact support if this repeats.", ['machine' => 'web-01', 'plan' => 'Daily', 'error' => 'Storage was not reachable.'], false],
        'public_ip.assigned' => ['Networking', 'Public IP assigned', 'A public address was added.', 'New public IP {{ip}}',
            "Hello {{name}},\n\nThe public address {{ip}} is now yours{{ip_target}}. It is billed until you release it.", ['ip' => '203.0.113.25', 'ip_target' => ' and points to web-01'], false],
        'load_balancer.ready' => ['Networking', 'Load balancer ready', 'A load balancer is ready.', 'Load balancer {{load_balancer}} is ready',
            "Hello {{name}},\n\n{{load_balancer}} now spreads traffic on {{ip}} across its machines.", ['load_balancer' => 'web-lb', 'ip' => '203.0.113.30'], false],
        'kubernetes.ready' => ['Containers', 'Kubernetes cluster ready', 'A cluster finished creating.', 'Cluster {{cluster}} is ready',
            "Hello {{name}},\n\nYour Kubernetes cluster {{cluster}} with {{nodes}} nodes is ready. Download its kubeconfig from the portal.", ['cluster' => 'prod', 'nodes' => '3'], false],
    ];

    /**
     * Every email: category, name, when, defaults, variables (with samples) and whether it is sent yet.
     *
     * @return array<string, array{category: string, name: string, when: string, subject: string, body: string, variables: array<string, string>, live: bool}>
     */
    public static function all(): array
    {
        $emails = [];
        foreach (self::EMAILS as $key => $e) {
            $emails[$key] = ['category' => $e[0], 'name' => $e[1], 'when' => $e[2], 'subject' => $e[3], 'body' => $e[4], 'variables' => [...self::STANDARD, ...($e[5] ?? [])], 'live' => $e[6] ?? true];
        }
        foreach (self::BILLING_EVENTS as $event => [$name, $next]) {
            $emails[self::billingKey($event)] = ['category' => 'Billing', 'name' => $name, 'when' => "CloudBill sent {$event}.", 'subject' => '{{subject}}',
                'body' => "Hello {{name}},\n\n{{body}}\n\n{$next}", 'variables' => [...self::STANDARD, 'event' => $event], 'live' => true];
        }

        return $emails;
    }

    public static function billingKey(string $event): string
    {
        return 'billing.'.str_replace('.', '_', $event);
    }

    /** A row per email with its default text where there is none yet; names and categories kept up to date. Staff's wording is never touched. */
    public static function sync(): void
    {
        foreach (self::all() as $key => $e) {
            $row = EmailTemplate::query()->whereKey($key)->first() ?? new EmailTemplate(['key' => $key, 'subject' => $e['subject'], 'body' => $e['body']]);
            $row->fill(['name' => $e['name'], 'category' => $e['category'], 'description' => $e['when'], 'is_live' => $e['live']])->save();
        }
    }
}
