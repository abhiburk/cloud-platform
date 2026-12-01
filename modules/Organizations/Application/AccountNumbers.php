<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use Illuminate\Support\Facades\DB;
use Modules\Site\Domain\Brand;

/**
 * Organization account numbers: the operator's prefix (Branding) and six random digits, e.g. JC-482913. Random rather
 * than counted, so the number of customers can't be read from them; unique (checked, and enforced by the database).
 */
final class AccountNumbers
{
    public function next(): string
    {
        $prefix = strtoupper(Brand::current()->account_number_prefix ?: 'AC');
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $number = $prefix.'-'.random_int(100000, 999999);
            if (! DB::table('organizations')->where('account_number', $number)->exists()) {
                return $number;
            }
        }
        throw new \RuntimeException('No free account number found; widen the range.');
    }
}
