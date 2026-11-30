<?php

declare(strict_types=1);

namespace Modules\Site\Domain;

/** The legal documents a portal can publish; the slug is its address (/legal/{slug}). */
enum LegalKind: string
{
    case Terms = 'terms';
    case Privacy = 'privacy';
    case AcceptableUse = 'acceptable_use';
    case Refund = 'refund';
    case DataProcessing = 'data_processing';

    public function title(): string
    {
        return match ($this) {
            self::Terms => 'Terms of service',
            self::Privacy => 'Privacy policy',
            self::AcceptableUse => 'Acceptable use policy',
            self::Refund => 'Refund and cancellation policy',
            self::DataProcessing => 'Data processing agreement',
        };
    }

    public function slug(): string
    {
        return str_replace('_', '-', $this->value);
    }

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom(str_replace('-', '_', $slug));
    }

    /** Accepted by ticking the box at sign-up. */
    public function acceptedAtSignUp(): bool
    {
        return in_array($this, [self::Terms, self::Privacy], true);
    }
}
