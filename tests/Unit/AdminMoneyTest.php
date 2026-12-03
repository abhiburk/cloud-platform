<?php

declare(strict_types=1);

use App\Filament\Support\Money;

it('formats decimal strings as money without floats, in Indian grouping for rupees', function (): void {
    expect(Money::format('1234567.5', 'INR'))->toBe('₹12,34,567.50')
        ->and(Money::format('999', 'INR'))->toBe('₹999.00')
        ->and(Money::format('-2948.825', 'INR'))->toBe('−₹2,948.82')
        ->and(Money::format('1234567.89', 'USD'))->toBe('$1,234,567.89')
        ->and(Money::format('12', 'AED'))->toBe('AED 12.00')
        ->and(Money::format('-0.001', 'INR'))->toBe('₹0.00')
        ->and(Money::format('99999999999999999999.99', 'EUR'))->toBe('€99,999,999,999,999,999,999.99')
        ->and(Money::of(null))->toBeNull()
        ->and(Money::of(['amount' => '500', 'currency' => 'INR']))->toBe('₹500.00');
});
