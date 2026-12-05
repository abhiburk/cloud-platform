<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

/**
 * What a notification is about, which decides who can turn it off. Security always reaches the person (email and
 * inbox); product news is email only and off until chosen; the rest are on until turned off, per organization.
 */
enum Category: string
{
    case Security = 'security';
    case Resources = 'resources';
    case Billing = 'billing';
    case Team = 'team';
    case Support = 'support';
    case Product = 'product';
    case Service = 'service';

    public function label(): string
    {
        return match ($this) {
            self::Security => 'Security',
            self::Resources => 'Resources',
            self::Billing => 'Billing alerts',
            self::Team => 'Team',
            self::Support => 'Support',
            self::Product => 'Product news',
            self::Service => 'Service notices',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Security => 'Sign-ins from a new device, password, email and two-step changes. Always on.',
            self::Resources => 'A machine you created is ready or failed, a resize finished, an action failed.',
            self::Billing => 'Wallet running low or empty, a failed payment, service about to stop, a new invoice.',
            self::Team => 'Your role changed, someone joined the organization.',
            self::Support => 'A reply to your ticket, and when one is resolved.',
            self::Product => 'New regions and features, now and then.',
            self::Service => 'Planned maintenance and incidents that affect your services. Always on.',
        };
    }

    /** Settings people choose per organization (security and product news are the person's own). */
    public function perOrganization(): bool
    {
        return in_array($this, [self::Resources, self::Billing, self::Team, self::Support], true);
    }
}
