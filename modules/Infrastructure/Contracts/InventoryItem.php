<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** One thing a cloud has (an offering, a zone, a template…): its id there, its name, and a few facts to tell it apart. */
final readonly class InventoryItem
{
    /** @param  array<string, string>  $details  e.g. ['CPU' => '2', 'Memory' => '4 GB', 'Zone' => 'Mumbai'] */
    public function __construct(public string $id, public string $name, public array $details = []) {}
}
