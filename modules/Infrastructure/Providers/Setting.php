<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Providers;

use Modules\Infrastructure\Contracts\InventoryKind;

/** One typed setting of a provider's connections (shown as a proper field, validated, with a default and help). */
final readonly class Setting
{
    /**
     * @param  'text'|'number'|'boolean'|'choice'|'inventory'|'inventory_multi'  $type
     * @param  array<string, string>  $choices  for 'choice'
     * @param  InventoryKind|null  $inventory  for 'inventory' and 'inventory_multi': a list read from the cloud (one, or several)
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type,
        public mixed $default = null,
        public string $help = '',
        public array $choices = [],
        public ?InventoryKind $inventory = null,
    ) {}
}
