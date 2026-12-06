<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Domain\EmailTemplate;

/**
 * Every email the portal sends, with its default subject and text (docs/PLATFORM_SETTINGS_PLAN.md §2). Senders name
 * their email by key and pass its variables (STANDARD ones always); {{body}} is the sender's own sentence where one
 * email covers several events. Staff reword any email in Settings → Email templates (stored as their own wording; the
 * default otherwise); "Reset to default" brings this text back. Emails marked coming are ready for features not built
 * yet. A test fails when the portal sends an email without a template here.
 */
final class EmailCatalog
{
    /** Standard variables with sample values (for the preview); every email has them. */
    public const array STANDARD = ['name' => 'Asha', 'organization' => 'Globex', 'brand' => 'Jeev Cloud', 'link' => 'https://portal.example.com/',
        'support_email' => 'support@example.com', 'subject' => 'Something happened', 'body' => 'The sentence the portal writes for this event, with its amounts and dates.'];

    /**
     * CloudBill events the portal emails about (kept in step with Billing's BillingAlerts::EVENTS by a test):
     * [name, what to do next]. {{body}} is the event's own sentence (amounts, dates) written from CloudBill's data.
     */
    public const array BILLING_EVENTS = [
        'wallet.balance_low' => ['Wallet running low', 'Add funds now so your machines and services keep running without a break. You can also turn on automatic top-ups in **Billing → Wallet**.'],
        'wallet.exhausted' => ['Wallet empty', 'Add funds now. If the balance stays empty, new resources can\'t be created and running ones may be stopped.'],
        'wallet.updated' => ['Wallet updated', 'Every top-up and charge is listed in **Billing → Wallet**.'],
        'payment.failed' => ['Payment failed', 'Nothing was charged. Try again, or pay with another card or method from **Billing → Payments**. If your bank declined it, they can tell you why.'],
        'payment.succeeded' => ['Payment received', 'Thank you. The receipt is in **Billing → Payments**.'],
        'payment_method.setup_failed' => ['Card not saved', 'Please add the card again, or use another one. Your bank may ask you to approve it.'],
        'payment_method.setup_succeeded' => ['Card saved', 'It will be used for automatic payments. You can change or remove it in **Billing → Payment methods**.'],
        'invoice.finalized' => ['Invoice issued', 'You can download the invoice as a PDF from **Billing → Invoices**.'],
        'billing_account.suspended' => ['Account suspended', 'Pay what is due or add funds to restore full access. Your data is kept while the account is suspended.'],
        'billing_account.readiness_changed' => ['Account readiness changed', 'Open the portal to see what is needed before you can create resources.'],
        'billing_account.postpaid_approved' => ['Pay-later approved', 'From now on you are billed monthly by invoice, with the payment terms shown in **Billing**.'],
        'billing_account.postpaid_rejected' => ['Pay-later not approved', 'You can keep using the prepaid wallet: add funds and start right away.'],
        'billing_account.budget_threshold_reached' => ['Budget alert', 'See what is using it in **Billing → Spend**, and adjust your budget there if you need to.'],
        'customer.verification_changed' => ['Identity check update', 'Open the portal to see the result and what to do next.'],
        'dunning.reminder_sent' => ['Payment reminder', 'Pay from **Billing → Invoices** to keep your account in good standing. If you have already paid, you can ignore this reminder.'],
        'enforcement.action_requested' => ['Account status changed', 'Open **Billing** to see what is due and how to restore full access.'],
        'promotional_credit.granted' => ['Credit added', 'Charges use this credit before your wallet until it runs out or expires.'],
        'promotional_credit.exhausted' => ['Trial credit used up', 'Add funds to keep things running: charges now come from your wallet.'],
        'usage.spike_detected' => ['Unusually high usage', 'If you didn\'t expect it, check your machines for runaway processes or access you didn\'t give, and change your passwords and API keys. You can see what is costing what in **Billing → Costs**.'],
        'promotional_credit.expired' => ['Trial ended', 'Add funds to keep things running: charges now come from your wallet.'],
    ];

    /**
     * key => [category, name, when it is sent, default subject, default text, own variables with samples, live (false: coming)].
     * Text: paragraphs separated by a blank line, **bold**, "- " for a list, {{variables}}. The button is added by the
     * sender (e.g. "Open web-01"); the footer (why they got it, company, support) by the layout.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: array<string, string>, 6?: bool}>
     */
    private const array EMAILS = [
        // Account
        'auth.verify_email' => ['Account', 'Confirm email address', 'Someone signed up, or changed their sign-in email.', 'Confirm your email address for {{brand}}',
            "Hello {{name}},\n\nPlease confirm that **{{email}}** is your email address. Use the button below; it works for {{expires_minutes}} minutes.\n\nIf you didn't sign up for {{brand}}, you can ignore this email: nothing happens without the confirmation.",
            ['email' => 'asha@globex.com', 'expires_minutes' => '60']],
        'auth.password_reset' => ['Account', 'Reset password', 'Someone asked to reset a password.', 'Reset your {{brand}} password',
            "Hello {{name}},\n\nWe received a request to reset the password for **{{email}}**. Use the button below to choose a new one; the link works for {{expires_minutes}} minutes.\n\nIf you didn't ask for this, you can ignore this email. Your password stays the same.",
            ['email' => 'asha@globex.com', 'expires_minutes' => '60']],
        'account.welcome' => ['Account', 'Welcome', 'Someone confirmed their email address after signing up.', 'Welcome to {{brand}}, {{name}}',
            "Hello {{name}},\n\nWelcome to {{brand}}. Your account is ready. To get started:\n\n- Finish setting up billing (a prepaid wallet starts right away).\n- Create your first machine: pick a region, an operating system and a plan.\n- Invite your team in **Organization → Team**.\n\nQuestions? Reply to this email or open a ticket in **Support**; we're happy to help."],
        'account.created_by_staff' => ['Account', 'Account set up for you', 'Staff set up an organization for someone new.', 'Your {{brand}} account for {{organization}} is ready',
            "Hello {{name}},\n\nWe've set up **{{organization}}** on {{brand}} for you, with you as its owner.\n\nChoose your password with the button below; the link works for {{expires_minutes}} minutes. Then sign in with **{{email}}**, finish setting up billing and create your first resources.\n\nIf you weren't expecting this, you can ignore this email.",
            ['organization' => 'Globex', 'email' => 'asha@globex.com', 'expires_minutes' => '60']],
        'account.organization_created' => ['Account', 'Organization set up for you', 'Staff set up an organization for someone with an account.', '{{organization}} is ready for you on {{brand}}',
            "Hello {{name}},\n\nWe've set up **{{organization}}** on {{brand}} for you, with you as its owner. Sign in as usual and choose it from the organization menu to finish setting up billing and create resources.",
            ['organization' => 'Globex']],
        'account.deleted' => ['Account', 'Account deleted', 'Someone deleted their account.', 'Your {{brand}} account was deleted',
            "Hello {{name}},\n\nThe account for **{{email}}** was deleted, together with everything that was only yours: sign-ins, API tokens, passkeys and notifications. Organizations you shared with others stay with them.\n\nIf you didn't do this, contact us at once at {{support_email}}.\n\nWe're sorry to see you go.",
            ['email' => 'asha@globex.com']],
        // Security
        'security.new_sign_in' => ['Security', 'New sign-in', 'Someone signed in from a device not seen before.', 'New sign-in to your {{brand}} account',
            "Hello {{name}},\n\nYour account was just signed in to from a new device:\n\n- Device: {{device}}\n- IP address: {{ip}}\n- Time: {{time}}\n\nIf this was you, there's nothing to do. If it wasn't, change your password now and turn on two-step sign-in.",
            ['device' => 'Chrome on macOS', 'ip' => '203.0.113.7', 'time' => 'Mon, Dec 7, 2026 9:30 AM UTC']],
        'security.password_changed' => ['Security', 'Password changed', 'A password was changed or reset.', 'Your {{brand}} password was changed',
            "Hello {{name}},\n\nThe password for your account was just changed.\n\nIf you did this, there's nothing to do. If you didn't, reset your password now and contact us at {{support_email}}."],
        'security.two_step_on' => ['Security', 'Two-step sign-in on', 'Someone turned on two-step sign-in.', 'Two-step sign-in is on',
            "Hello {{name}},\n\nTwo-step sign-in is now on for your account: signing in also asks for a code from your authenticator app. Keep your recovery codes somewhere safe.\n\nIf you didn't do this, contact us at {{support_email}}."],
        'security.two_step_off' => ['Security', 'Two-step sign-in off', 'Someone turned off two-step sign-in.', 'Two-step sign-in was turned off',
            "Hello {{name}},\n\nTwo-step sign-in was turned off for your account: signing in no longer asks for a code.\n\nIf you didn't do this, change your password now and turn it back on."],
        'security.passkey_added' => ['Security', 'Passkey added', 'Someone added a passkey.', 'A passkey was added to your account',
            "Hello {{name}},\n\nThe passkey **{{passkey}}** can now sign in to your account.\n\nIf you didn't add it, remove it in **Account → Passkeys** and change your password.",
            ['passkey' => 'MacBook Touch ID']],
        'security.passkey_removed' => ['Security', 'Passkey removed', 'Someone removed a passkey.', 'A passkey was removed from your account',
            "Hello {{name}},\n\nA passkey was removed and can no longer sign in to your account.\n\nIf you didn't do this, check **Account → Passkeys** and change your password."],
        'security.email_changed' => ['Security', 'Sign-in email changed', 'Both addresses hear the sign-in email was changed.', 'Your sign-in email was changed',
            "Hello {{name}},\n\nThe email for signing in to {{brand}} changed from **{{old_email}}** to **{{new_email}}**. The new address must be confirmed before it can be used.\n\nIf you didn't make this change, contact us right away at {{support_email}}.",
            ['old_email' => 'asha@old.example', 'new_email' => 'asha@globex.com']],
        // Team
        'team.invitation' => ['Team', 'Invitation to an organization', 'Someone was invited to an organization.', 'Join {{organization}} on {{brand}}',
            "Hello,\n\n{{inviter}} invited you to join **{{organization}}** on {{brand}} as {{role}}.\n\nAccept with the button below. The invitation expires on {{expires}}. If you don't have an account yet, you can create one on the way.\n\nIf you weren't expecting this, you can ignore this email.",
            ['inviter' => 'Ravi', 'role' => 'Member', 'expires' => '14 Dec 2026']],
        'team.role_changed' => ['Team', 'Role changed', 'Someone\'s role in an organization changed.', 'Your role in {{organization}} changed',
            "Hello {{name}},\n\nYou are now **{{role}}** in {{organization}}. What you can see and do there follows your new role.\n\nQuestions about it? Ask an owner of {{organization}}.",
            ['role' => 'Admin']],
        'team.member_joined' => ['Team', 'Member joined', 'Someone joined an organization.', '{{member}} joined {{organization}}',
            "Hello {{name}},\n\n**{{member}}** ({{member_email}}) accepted the invitation and joined {{organization}} as {{role}}.\n\nOwners and admins manage members and their roles in **Organization → Team**.",
            ['member' => 'Ravi', 'member_email' => 'ravi@globex.com', 'role' => 'Member']],
        // Machines
        'machine.ready' => ['Machines', 'Machine ready', 'A new machine is running.', 'Your machine {{machine}} is ready',
            "Hello {{name}},\n\nYour new machine **{{machine}}** is up and running.\n\n- Public IP: {{ip}}\n\nOpen it in the portal to connect with the console or SSH, watch its metrics, or change its settings.",
            ['machine' => 'web-01', 'ip' => '203.0.113.10']],
        'machine.resized' => ['Machines', 'Machine resized', 'A resize finished.', '{{machine}} is now {{size}}',
            "Hello {{name}},\n\n**{{machine}}** was resized to **{{size}}**. It is stopped so the change can take effect: start it from the portal when you're ready.\n\nThe new plan's price applies from now on.",
            ['machine' => 'web-01', 'size' => 'Standard']],
        'machine.failed' => ['Machines', 'Machine action failed', 'Creating or changing a machine failed.', 'Something went wrong with {{machine}}',
            "Hello {{name}},\n\n{{subject}}.\n\nWhat the cloud reported: {{error}}\n\nNothing was charged for the part that failed. Try again from the portal; if it fails again, open a support ticket and we'll look into it.",
            ['machine' => 'web-01', 'error' => 'The cloud reported an error.']],
        'machine.addon' => ['Machines', 'Machine add-on update', 'An add-on was set up, or could not be.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nYou can see the machine's add-ons on its page in the portal."],
        // Storage
        'volume.notice' => ['Storage', 'Volume update', 'A volume was created, attached, resized or snapshotted, or that failed.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nAll your volumes are in **Storage → Volumes**."],
        // Networking
        'network.delete_failed' => ['Networking', 'Network not deleted', 'Deleting a network failed.', 'Couldn\'t delete {{network}}',
            "Hello {{name}},\n\nThe network **{{network}}** couldn't be deleted.\n\nWhat the cloud reported: {{error}}\n\nA network can be deleted only when no machine uses it. Try again from the portal; if it keeps failing, contact support.",
            ['network' => 'backend-net', 'error' => 'A machine still uses this network.']],
        'vpc.ready' => ['Networking', 'VPC ready', 'A new VPC is ready.', 'Your VPC {{vpc}} is ready',
            "Hello {{name}},\n\nYour VPC **{{vpc}}** ({{cidr}}) is ready. Next, add tiers for your machines and set the network ACLs that control traffic between them.",
            ['vpc' => 'prod-vpc', 'cidr' => '10.10.0.0/16']],
        'vpc.failed' => ['Networking', 'VPC not created', 'Creating a VPC failed.', 'Couldn\'t create {{vpc}}',
            "Hello {{name}},\n\nThe VPC **{{vpc}}** couldn't be created.\n\nWhat the cloud reported: {{error}}\n\nNothing was charged. Try again from the portal; if it fails again, open a support ticket.",
            ['vpc' => 'prod-vpc', 'error' => 'The cloud reported an error.']],
        'vpc.tier_ready' => ['Networking', 'VPC tier ready', 'A tier was added to a VPC.', 'Tier {{tier}} is ready in {{vpc}}',
            "Hello {{name}},\n\nThe tier **{{tier}}** ({{cidr}}) is ready in {{vpc}}. Machines you create in it get addresses from this range.",
            ['vpc' => 'prod-vpc', 'tier' => 'web', 'cidr' => '10.10.1.0/24']],
        // Support
        'support.update' => ['Support', 'Support ticket update', 'The team replied to a ticket, or solved it.', '[{{ticket}}] {{ticket_subject}}',
            "Hello {{name}},\n\n{{body}}\n\nReply in the portal to continue the conversation on ticket {{ticket}}.",
            ['ticket' => 'T-1042', 'ticket_subject' => 'Cannot reach my machine']],
        // Limits
        'quota.near_limit' => ['Limits', 'Near a limit', 'An organization uses most of one of its limits.', '{{subject}}',
            "Hello {{name}},\n\n{{organization}} is using **{{used}} of {{limit}}** {{resource}}. {{body}}\n\nLimits keep accounts safe from mistakes and abuse; raising one is usually quick.",
            ['resource' => 'vCPUs', 'used' => '14', 'limit' => '16']],
        'quota.request_answered' => ['Limits', 'Limit request answered', 'Staff approved or declined a request for higher limits.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nYour current limits are in **Organization → Limits**."],
        // Orders
        'order.one_time' => ['Orders', 'One-time service update', 'A one-time service was done or cancelled.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nYour services are in **Marketplace → Services**. Questions about it? Reply in the order's support ticket."],
        'order.account_service' => ['Orders', 'Account service update', 'An account service started or ended.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nYour services and their billing are in **Marketplace → Services**."],
        // Billing (the portal's own)
        'billing.identity_confirmed' => ['Billing', 'Identity confirmed', 'Staff confirmed an organization\'s identity details.', 'Identity confirmed for {{organization}}',
            "Hello {{name}},\n\nWe've confirmed the identity details for **{{organization}}**. You can now finish setting up billing and start creating resources."],
        'billing.identity_rejected' => ['Billing', 'Identity not confirmed', 'Staff couldn\'t confirm an organization\'s identity details.', 'We couldn\'t confirm the identity details for {{organization}}',
            "Hello {{name}},\n\nWe couldn't confirm the identity details for **{{organization}}**.\n\nReason: {{reason}}\n\nYou can try again with another method, or reply to this email if you think this is a mistake.",
            ['reason' => 'The document was not readable.']],
        'billing.ready' => ['Billing', 'Ready to start', 'An organization\'s billing is set up.', '{{organization}} is ready on {{brand}}',
            "Hello {{name}},\n\nBilling for **{{organization}}** is set up. You can create machines, volumes and networks now.\n\nNeed a hand with the first one? Our help guides walk you through it."],
        'billing.postpaid_unavailable' => ['Billing', 'Pay later not available', 'Pay-later by invoice can\'t be offered.', 'Pay later isn\'t available for {{organization}}',
            "Hello {{name}},\n\nWe can't offer pay later by invoice to **{{organization}}** at the moment.\n\nYou can still start right away with a prepaid wallet: add funds and pay only for what you use."],
        'billing.trial_ending' => ['Billing', 'Trial credit ends soon', 'An organization\'s trial credit is about to end.', 'Your trial credit ends on {{ends_at}}',
            "Hello {{name}},\n\n**{{amount}}** of trial credit is left for {{organization}} until **{{ends_at}}**. After that, charges come from your wallet.\n\nAdd funds before then so nothing stops.",
            ['amount' => 'INR 450.00', 'ends_at' => '14 Dec 2026, 10:00']],
        'billing.renewal_reminder' => ['Billing', 'Terms renew soon', 'Fixed terms renew in a few days.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nTo change how something is billed (or stop it renewing), open it in the portal and choose **Change billing** before it renews."],
        // Organization closure
        'closure.scheduled' => ['Account', 'Closure scheduled', 'An organization will close (to its members).', '{{organization}} will close on {{when}}',
            "Hello {{name}},\n\n{{owner}} asked to close **{{organization}}**. On **{{when}}** everyone loses access to it.\n\nSave anything you need from it before then. The owner can cancel the closing until that date.",
            ['owner' => 'Ravi', 'when' => '31 Dec 2026']],
        'closure.scheduled_owner' => ['Account', 'Closure scheduled (owner)', 'The owner, when the organization will close.', '{{organization}} will close on {{when}}',
            "Hello {{name}},\n\nAs you asked, **{{organization}}** will close on **{{when}}**. Then everyone loses access to it.\n\nChanged your mind? Cancel the closing with the button below, or in **Organization → Settings**, any time before then.",
            ['when' => '31 Dec 2026']],
        'closure.cancelled' => ['Account', 'Closure cancelled', 'An organization stays open.', '{{organization}} stays open',
            "Hello {{name}},\n\n{{owner}} cancelled closing **{{organization}}**. Everything stays as it was.", ['owner' => 'Ravi']],
        'closure.not_closed' => ['Account', 'Closure stopped', 'An organization could not be closed.', '{{organization}} was not closed',
            "Hello {{name}},\n\n**{{organization}}** couldn't be closed yet:\n\n{{reasons}}\n\nOnce that's done, ask to close it again from **Organization → Settings**.",
            ['reasons' => 'An invoice is still unpaid.']],
        'closure.closed' => ['Account', 'Organization closed', 'An organization is closed.', '{{organization}} is closed',
            "Hello {{name}},\n\n**{{organization}}** was closed as its owner asked. Its invoices stay available from support for as long as the law requires.\n\nThank you for using {{brand}}."],
        'general.notice' => ['Other', 'Other notice', 'A notice without an email of its own.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}"],
        // Announcements (Customers → Announcements): service notices, always sent.
        'announcement.published' => ['Announcements', 'Announcement', 'Staff published a maintenance, incident or news notice.', '{{kind}}: {{title}}',
            "Hello {{name}},\n\n**{{title}}**\n\nWhen: **{{when}}**\n\n{{message}}\n\nWe'll let you know if anything changes. Questions? Contact us at {{support_email}}.",
            ['title' => 'Network maintenance in Mumbai', 'kind' => 'Planned maintenance', 'when' => 'Sat, 12 Dec 2026, 02:00 – 04:00 IST', 'message' => 'Machines stay up; the console may be unavailable for a few minutes.']],
        'announcement.reminder' => ['Announcements', 'Announcement reminder', 'A scheduled notice starts soon.', 'Reminder: {{title}}',
            "Hello {{name}},\n\nA reminder: **{{title}}** is coming up.\n\nWhen: **{{when}}**\n\n{{message}}",
            ['title' => 'Network maintenance in Mumbai', 'when' => 'Sat, 12 Dec 2026, 02:00 – 04:00 IST', 'message' => 'Machines stay up; the console may be unavailable for a few minutes.']],
        'announcement.updated' => ['Announcements', 'Announcement updated', 'A published notice changed (time or details).', 'Updated: {{title}}',
            "Hello {{name}},\n\nThe details of **{{title}}** changed. Here is the latest:\n\nWhen: **{{when}}**\n\n{{message}}",
            ['title' => 'Network maintenance in Mumbai', 'when' => 'Sun, 13 Dec 2026, 02:00 – 04:00 IST', 'message' => 'Moved by one day.']],
        'announcement.cancelled' => ['Announcements', 'Announcement cancelled', 'A published notice was cancelled.', 'Cancelled: {{title}}',
            "Hello {{name}},\n\nThe {{kind_lower}} **{{title}}** planned for {{when}} is cancelled. Nothing changes for you.",
            ['title' => 'Network maintenance in Mumbai', 'kind_lower' => 'planned maintenance', 'when' => 'Sat, 12 Dec 2026, 02:00 – 04:00 IST']],
        // Staff (the admin's own emails)
        'staff.alert' => ['Staff', 'Staff alert', 'Something in the admin needs a person (a cloud is unreachable, emails fail…).', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\nOpen the admin for details."],
        'staff.ticket' => ['Staff', 'Ticket notice to staff', 'A customer opened or replied to a support ticket.', '{{subject}}',
            "Hello {{name}},\n\n{{body}}\n\n{{quote}}"],
        // Ready for features still to come: sent once the feature ships.
        'backup.completed' => ['Storage', 'Backup completed', 'A scheduled backup finished.', 'Backup of {{machine}} completed',
            "Hello {{name}},\n\nThe {{plan}} backup of **{{machine}}** finished at {{time}}. You can restore it from the machine's **Backups** tab.",
            ['machine' => 'web-01', 'plan' => 'Daily', 'time' => '12 Dec 2026, 02:00']],
        'backup.failed' => ['Storage', 'Backup failed', 'A scheduled backup failed.', 'Backup of {{machine}} failed',
            "Hello {{name}},\n\nThe {{plan}} backup of **{{machine}}** couldn't be completed: {{error}}\n\nThe next backup runs as scheduled. Contact support if this happens again.",
            ['machine' => 'web-01', 'plan' => 'Daily', 'error' => 'Storage was not reachable.']],
        'public_ip.assigned' => ['Networking', 'Public IP assigned', 'A public address was added.', 'New public IP {{ip}}',
            "Hello {{name}},\n\nThe public address **{{ip}}** is now yours{{ip_target}}. It is billed until you release it.",
            ['ip' => '203.0.113.25', 'ip_target' => '']],
        'load_balancer.ready' => ['Networking', 'Load balancer ready', 'A load balancer is ready.', 'Load balancer {{load_balancer}} is ready',
            "Hello {{name}},\n\n**{{load_balancer}}** now spreads traffic on {{ip}} across its machines.",
            ['load_balancer' => 'web-lb', 'ip' => '203.0.113.30']],
        'load_balancer.failed' => ['Networking', 'Load balancer not created', 'Creating a load balancer failed.', 'Couldn\'t create load balancer {{load_balancer}}',
            "Hello {{name}},\n\nThe load balancer **{{load_balancer}}** couldn't be created.\n\nWhat the cloud reported: {{error}}\n\nNothing was charged. Check its ports and machines, then try again; if it fails again, open a support ticket.",
            ['load_balancer' => 'web-lb', 'error' => 'The port is already in use on this address.']],
        'machine.alert_firing' => ['Resources', 'Machine alert', 'A machine\'s metric stayed above an alert\'s threshold.', '{{machine}}: {{metric}} is high',
            "Hello {{name}},\n\nAn alert on **{{machine}}** fired: {{alert}}. It is now **{{value}}**.\n\nOpen the machine's metrics to see what's happening. We'll tell you when it's back to normal.",
            ['machine' => 'web-01', 'alert' => 'CPU above 90 % for 10 minutes', 'value' => '97 %', 'metric' => 'CPU']],
        'machine.alert_resolved' => ['Resources', 'Machine alert resolved', 'A machine\'s metric came back below an alert\'s threshold.', '{{machine}}: {{metric}} is back to normal',
            "Hello {{name}},\n\n{{metric}} on **{{machine}}** is back to normal: **{{value}}**, at or below the alert ({{alert}}).",
            ['machine' => 'web-01', 'alert' => 'CPU above 90 % for 10 minutes', 'value' => '42 %', 'metric' => 'CPU']],
        'kubernetes.ready' => ['Containers', 'Kubernetes cluster ready', 'A cluster finished creating.', 'Cluster {{cluster}} is ready',
            "Hello {{name}},\n\nYour Kubernetes cluster **{{cluster}}** with {{nodes}} nodes is ready.\n\nOpen it in the portal and download its kubeconfig from the **Access** tab, then run `kubectl get nodes` to see it.",
            ['cluster' => 'prod', 'nodes' => '3']],
        'kubernetes.failed' => ['Containers', 'Kubernetes cluster not created', 'Creating a cluster failed.', 'Couldn\'t create cluster {{cluster}}',
            "Hello {{name}},\n\nThe Kubernetes cluster **{{cluster}}** couldn't be created.\n\nWhat the cloud reported: {{error}}\n\nNothing is charged for a cluster that wasn't made. Try again, perhaps with fewer or smaller nodes; if it fails again, open a support ticket.",
            ['cluster' => 'prod', 'error' => 'Not enough capacity for the nodes.']],
    ];

    /**
     * Every email: category, name, when, defaults, variables (with samples) and whether it is sent yet.
     *
     * @return array<string, array{category: string, name: string, when: string, subject: string, body: string, variables: array<string, string>, live: bool}>
     */
    public static function all(): array
    {
        $emails = [];
        foreach (self::entries() as $key => $e) {
            // Customer emails end with the team's sign-off (part of the text, so staff can change it).
            $str = static fn (mixed $v): string => is_string($v) ? $v : '';
            [$category, $name, $when, $subject, $body] = [$str($e[0]), $str($e[1]), $str($e[2]), $str($e[3]), $str($e[4])];
            $own = [];
            foreach (is_array($e[5] ?? null) ? $e[5] : [] as $var => $sample) {
                $own[(string) $var] = $str($sample);
            }
            $emails[$key] = ['category' => $category, 'name' => $name, 'when' => $when, 'subject' => $subject,
                'body' => $category === 'Staff' ? $body : $body."\n\nThe {{brand}} team", 'variables' => [...self::STANDARD, ...$own], 'live' => ($e[6] ?? true) === true];
        }
        foreach (self::BILLING_EVENTS as $event => [$name, $next]) {
            $emails[self::billingKey($event)] = ['category' => 'Billing', 'name' => $name, 'when' => "CloudBill sent {$event}.", 'subject' => '{{subject}}',
                'body' => "Hello {{name}},\n\n{{body}}\n\n{$next}\n\nThe {{brand}} team", 'variables' => [...self::STANDARD, 'event' => $event], 'live' => true];
        }

        return $emails;
    }

    /** @return array<string, list<mixed>> */
    private static function entries(): array
    {
        return self::EMAILS;
    }

    public static function billingKey(string $event): string
    {
        return 'billing.'.str_replace('.', '_', $event);
    }

    private static function wordingRequired(): bool
    {
        return (collect(Schema::getColumns('email_templates'))->firstWhere('name', 'body')['nullable'] ?? true) === false;
    }

    /** A row per email where there is none yet; names and categories kept up to date. Staff's wording is never touched. */
    public static function sync(): void
    {
        EmailTemplate::query()->whereNotIn('key', array_keys(self::all()))->delete();   // emails a release replaced
        foreach (self::all() as $key => $e) {
            // Rows hold staff's wording only (empty: the default). Before 2026_12_31 the columns were required.
            $row = EmailTemplate::query()->whereKey($key)->first()
                ?? new EmailTemplate(self::wordingRequired() ? ['key' => $key, 'subject' => $e['subject'], 'body' => $e['body']] : ['key' => $key]);
            $row->fill(['name' => $e['name'], 'category' => $e['category'], 'description' => $e['when'], 'is_live' => $e['live']])->save();
        }
    }
}
