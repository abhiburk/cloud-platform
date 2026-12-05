<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Carbon\CarbonImmutable;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Http\Middleware\EnsureReadyForService;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;

/**
 * CloudBill events the organization's billing people should hear about, as notifications (inbox and email, as each
 * chose). Invoices only go to the inbox: CloudBill emails the documents itself, as it does receipts.
 */
final readonly class BillingAlerts
{
    public function __construct(private Notifier $notifier) {}

    /** CloudBill events the portal acts on; its webhook endpoint subscribes to them (`platform:cloudbill:webhooks`). */
    public const array EVENTS = ['billing_account.readiness_changed', 'billing_account.postpaid_approved', 'billing_account.postpaid_rejected', 'billing_account.suspended',
        'billing_account.budget_threshold_reached', 'customer.verification_changed', 'dunning.reminder_sent', 'enforcement.action_requested', 'promotional_credit.granted', 'promotional_credit.exhausted', 'promotional_credit.expired', 'invoice.finalized', 'payment.failed', 'payment.succeeded',
        'payment_method.setup_failed', 'payment_method.setup_succeeded', 'wallet.balance_low', 'wallet.exhausted', 'wallet.updated', 'usage.spike_detected'];

    /** @param  array<string, mixed>  $object  the event's data.object */
    public function handle(string $type, array $object): void
    {
        $account = $object['billing_account_id'] ?? (($object['object'] ?? null) === 'billing_account' ? ($object['id'] ?? null)
            : (is_array($object['billing_account'] ?? null) ? ($object['billing_account']['id'] ?? null) : null));   // an enforcement_action
        if (! is_string($account)) {
            return;
        }
        $message = $this->message($type, $object);
        if ($message === null) {
            return;
        }
        foreach (BillingProfile::query()->where('cloudbill_billing_account_id', $account)->pluck('organization_id') as $organizationId) {
            $organization = Organization::query()->whereKey($organizationId)->first();
            if ($organization !== null) {
                $this->notifier->toMembers($organization, new PortalMessage(Category::Billing, $message[0], $message[1], $message[2], $message[3], $organization->id, $message[4], template: 'billing.'.str_replace('.', '_', $type), vars: ['event' => $type]),
                    Permission::ViewBilling);
            }
        }
    }

    /** "16 Dec 2026" from CloudBill's timestamp, or "its end date". */
    private static function day(mixed $at): string
    {
        return is_string($at) ? CarbonImmutable::parse($at)->format('j M Y') : 'its end date';
    }

    /** @param  array<string, mixed>  $o */
    private static function reason(array $o): ?string
    {
        return is_string($o['reason_code'] ?? null) ? $o['reason_code'] : null;
    }

    /** @param  array<string, mixed>  $o */
    private static function times(array $o): string
    {
        return is_string($o['times_usual'] ?? null) && is_numeric($o['times_usual']) ? rtrim(rtrim($o['times_usual'], '0'), '.') : 'several';
    }

    /**
     * "compute.instance.hours" → "machine hours" (the meters the portal sends; others read plainly).
     *
     * @param  array<string, mixed>  $o
     */
    private static function meter(array $o): string
    {
        $code = is_string($o['meter'] ?? null) ? $o['meter'] : '';

        return match ($code) {
            'compute.instance.hours' => 'machine hours', 'compute.memory.hours' => 'memory hours', 'storage.volume.hours' => 'disk usage',
            'network.bandwidth.gb', 'network.egress.gb' => 'outgoing traffic (GB)', 'storage.snapshot.hours' => 'snapshot storage', 'storage.backup.hours' => 'backup storage',
            'storage.image.hours' => 'template and ISO storage', 'network.ip_address.hours' => 'public IP hours', 'network.load_balancer.hours' => 'load balancer hours',
            'network.network.hours' => 'network hours', 'network.vpc.hours' => 'VPC hours', 'network.vpn_connection.hours' => 'VPN connection hours',
            'license.os.hours' => 'licensed OS hours', 'service.addon.hours' => 'add-on hours',
            default => $code === '' ? 'usage' : str_replace(['.', '_'], ' ', $code),
        };
    }

    private static function number(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.') : '—';
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array{0: string, 1: string, 2: string, 3: 'info'|'success'|'warning'|'danger', 4: bool}|null title, body, link, level, email
     */
    private function message(string $type, array $o): ?array
    {
        $amount = static fn (mixed $m): string => is_array($m) && isset($m['amount'], $m['currency']) ? "{$m['currency']} {$m['amount']}" : '';

        return match ($type) {
            'wallet.balance_low' => ['Your wallet is running low', 'Add funds so your machines, disks and networks keep running without a break.', '/billing/add-funds', 'warning', true],
            'wallet.exhausted' => ['Your wallet is empty', trim('The latest charges could not be covered'.(($u = $amount($o['unfunded_amount'] ?? null)) === '' ? '' : " ({$u} short)").'. Add funds now: if it stays unpaid, your resources will be stopped.'), '/billing/add-funds', 'danger', true],
            'payment.failed' => ['A payment failed', trim('A payment '.(($p = $amount($o['amount'] ?? null)) === '' ? '' : "of {$p} ").'did not go through. Try again or use another card.'), '/billing/payments', 'danger', true],
            'billing_account.suspended' => ['Your account is suspended', 'Billing is suspended, so new resources cannot be created. Pay what is due or add funds to continue.', '/billing', 'danger', true],
            // Trial (and other promotional) credit: granted, used up, ended. Credit given back by a lowered charge is silent.
            'promotional_credit.granted' => match ($o['kind'] ?? null) {
                'trial' => ['You have '.$amount(['amount' => $o['amount'] ?? null, 'currency' => $o['currency'] ?? null]).' of trial credit',
                    'Use it on anything until '.self::day($o['expires_at'] ?? null).'. No top-up needed to start: charges come from it first.', '/', 'success', true],
                'given_back' => null,
                default => ['Credit added: '.$amount(['amount' => $o['amount'] ?? null, 'currency' => $o['currency'] ?? null]),
                    trim((is_string($o['reason'] ?? null) ? $o['reason'].'. ' : '').(is_string($o['expires_at'] ?? null) ? 'Use it by '.self::day($o['expires_at']).'.' : '')), '/billing/offers', 'success', false],
            },
            'promotional_credit.exhausted' => ($o['kind'] ?? null) === 'trial'
                ? ['Your trial credit is used up', 'Charges now come from your wallet. Add funds to keep things running.', '/billing/add-funds', 'warning', true] : null,
            'promotional_credit.expired' => ($o['kind'] ?? null) === 'trial'
                ? ['Your trial has ended', 'What was left of the trial credit has expired. Charges now come from your wallet.', '/billing/add-funds', 'info', true] : null,
            // CloudBill's reminder campaign; CloudBill's own channels already emailed it, so the inbox only.
            'dunning.reminder_sent' => (function () use ($o, $amount): array {
                $r = is_array($o['reminder'] ?? null) ? $o['reminder'] : [];
                $doc = is_array($o['document'] ?? null) ? $o['document'] : [];
                $number = is_string($doc['number'] ?? null) ? $doc['number'] : 'An invoice';
                $late = is_int($r['days_overdue'] ?? null) ? $r['days_overdue'] : 0;
                $in = is_int($r['days_until_due'] ?? null) ? $r['days_until_due'] : 0;
                $link = ($doc['type'] ?? null) === 'invoice' && is_string($doc['id'] ?? null) ? "/billing/invoices/{$doc['id']}" : '/billing/invoices';
                $due = $amount($r['amount_due'] ?? null);

                return $late > 0
                    ? ["{$number} is overdue by {$late} ".($late === 1 ? 'day' : 'days'), trim("{$due} is still to pay. Pay it so your account is not restricted."), $link, 'danger', false]
                    // CloudBill counts days until the due date ends: 1 on the due date itself, 2 the day before.
                    : ["{$number} is due ".match (true) {
                        $in <= 1 => 'today', $in === 2 => 'tomorrow', default => 'in '.($in - 1).' days'
                    },
                        trim("{$due} to pay by ".($doc['due_date'] ?? 'its due date').'.'), $link, 'warning', false];
            })(),
            'enforcement.action_requested' => match ($o['action'] ?? null) {
                'restrict' => ['Your account is restricted', 'Because '.EnsureReadyForService::because(self::reason($o)).'. Until then nothing new can be created or started; what runs keeps running.', '/billing', 'danger', true],
                'suspend' => ['Your account is suspended', 'Because '.EnsureReadyForService::because(self::reason($o)).'. Your machines are being stopped; disks, addresses and data are kept.', '/billing', 'danger', true],
                'terminate' => ['Your account is being closed', 'Your machines are stopped. Pay what is due now: staff will contact you before anything is deleted.', '/billing', 'danger', true],
                'resume' => ['Your account is active again', 'The machines stopped by the suspension are starting again.', '/', 'success', true],
                'lift_restriction' => ['Your account is no longer restricted', 'You can create and start resources again.', '/', 'success', false],
                default => null,
            },
            'billing_account.budget_threshold_reached' => (function () use ($o, $amount): array {
                $share = is_string($o['threshold'] ?? null) && is_numeric($o['threshold']) ? (int) round((float) $o['threshold'] * 100) : 0;
                $over = $share >= 100;

                return [$over ? 'You have reached your monthly budget' : "You've used {$share}% of your monthly budget",
                    trim("{$amount($o['spend'] ?? null)} of {$amount($o['budget'] ?? null)} so far this month, before tax.".($over ? ' Nothing is stopped: the budget only warns.' : '')),
                    '/billing/costs', $over ? 'danger' : 'warning', true];
            })(),
            // CloudBill saw a meter's usage in 24 hours several times the usual day: runaway work or someone else using the account.
            'usage.spike_detected' => ['Unusually high usage: about '.self::times($o).' times your usual day',
                'In the last 24 hours your '.self::meter($o).' reached '.self::number($o['last_24h'] ?? null).', against about '.self::number($o['daily_average'] ?? null)
                .' on a usual day. If you did not expect this, check your machines for runaway processes or access you did not give, and change your passwords and API keys.',
                '/billing/costs', 'warning', true],
            'invoice.finalized' => [($o['kind'] ?? null) === 'prepayment' ? 'Top-up invoice issued' : 'New invoice issued', trim('Invoice '.(is_string($o['number'] ?? null) ? $o['number'] : '').' is ready to view and download.'),
                is_string($o['id'] ?? null) ? "/billing/invoices/{$o['id']}" : '/billing/invoices', 'info', false],
            default => null,
        };
    }
}
