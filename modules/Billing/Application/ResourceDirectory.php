<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The portal's own name and project of resources CloudBill names by kind and id ("machine:{uuid}"), for invoices and
 * terms. Resources the portal no longer has are simply missing.
 */
final class ResourceDirectory
{
    /**
     * @param  list<string>  $keys  "machine:{id}", "volume:{id}", "network:{id}"
     * @return array<string, array{name: string, project: array{id: string, name: string}|null}>
     */
    public static function describe(array $keys): array
    {
        $found = [];
        // shortcut: reads the resource tables directly; move behind contracts if those modules leave this database.
        foreach (['machine' => 'machines', 'volume' => 'volumes', 'network' => 'networks'] as $kind => $table) {
            $ids = array_values(array_filter(array_map(static fn (string $k): string => substr($k, strlen($kind) + 1),
                array_filter($keys, static fn (string $k): bool => str_starts_with($k, "{$kind}:"))), Str::isUuid(...)));
            foreach ($ids === [] ? [] : DB::table($table)->whereIn("{$table}.id", $ids)->leftJoin('projects', 'projects.id', '=', "{$table}.project_id")
                ->get(["{$table}.id", "{$table}.name", 'projects.id as project_id', 'projects.name as project_name']) as $row) {
                $found["{$kind}:{$row->id}"] = ['name' => (string) $row->name,
                    'project' => $row->project_id === null ? null : ['id' => (string) $row->project_id, 'name' => (string) $row->project_name]];
            }
        }

        return $found;
    }
}
