<?php

declare(strict_types=1);

namespace App\Filament\Resources\Quotas;

use Modules\Catalog\Domain\Region;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/** Choices for quota forms: the registered resources and the regions. */
final class QuotaOptions
{
    /** @return array<string, string> */
    public static function resources(): array
    {
        $options = [];
        foreach (app(QuotaRegistry::class)->all() as $r) {
            $options[$r->key] = "{$r->group} · {$r->label}".self::unit($r);
        }

        return $options;
    }

    public static function label(string $key): string
    {
        return self::resources()[$key] ?? $key;
    }

    /** @return array<string, string> */
    public static function regions(): array
    {
        return Region::query()->orderBy('sort')->pluck('name', 'id')->all();
    }

    private static function unit(QuotaResource $r): string
    {
        return match ($r->unit) {
            QuotaUnit::Gigabytes => ' (GB)', QuotaUnit::Cores => ' (cores)', QuotaUnit::Count => '',
        };
    }
}
