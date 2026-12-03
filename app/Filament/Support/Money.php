<?php

declare(strict_types=1);

namespace App\Filament\Support;

/** Shows CloudBill's decimal strings as money ("₹1,24,500.00"), never through floats. */
final class Money
{
    private const array SYMBOLS = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'];

    public static function format(mixed $amount, ?string $currency): string
    {
        $text = is_int($amount) ? (string) $amount : $amount;   // floats are refused: money never passes through them
        $value = is_string($text) && is_numeric($text) && preg_match('/^-?\d+(\.\d+)?$/', $text) === 1 ? bcadd($text, '0', 2) : '0.00';
        $negative = str_starts_with($value, '-');
        [$whole, $cents] = explode('.', ltrim($value, '-'));
        $grouped = $currency === 'INR' ? self::indian($whole) : (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $symbol = self::SYMBOLS[$currency ?? ''] ?? (($currency ?? '').' ');

        return ($negative && bccomp($value, '0', 2) !== 0 ? '−' : '').$symbol.$grouped.'.'.$cents;
    }

    /** @param  array{amount?: mixed, currency?: mixed}|null  $money */
    public static function of(?array $money): ?string
    {
        return $money === null || ! isset($money['amount']) ? null : self::format($money['amount'], is_string($money['currency'] ?? null) ? $money['currency'] : null);
    }

    /** Lakh and crore grouping: the last three digits, then pairs (12,34,567). */
    private static function indian(string $whole): string
    {
        if (strlen($whole) <= 3) {
            return $whole;
        }
        $head = substr($whole, 0, -3);

        return (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $head).','.substr($whole, -3);
    }
}
