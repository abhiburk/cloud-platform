<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Support\RelatedTables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * One tab of a record page (as in CloudBill's admin): the owner's related records of one kind. The scope
 * ("organization.machines", …) is resolved by RelatedTables.
 */
class RelatedRecordsTable extends TableWidget
{
    public string $scope = '';

    public string $ownerId = '';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        $spec = RelatedTables::spec($this->scope, $this->ownerId);

        return $table->query(static fn (): Builder => ($spec['query'])())
            ->heading(null)->columns($spec['columns'])->defaultSort($spec['sort'], 'desc')
            ->recordUrl($spec['url'] ?? null)->recordActions($spec['actions'] ?? [])->groups($spec['groups'] ?? [])->defaultGroup($spec['group'] ?? null)
            ->paginated([10, 25, 50])->defaultPaginationPageOption(10)
            ->emptyStateHeading($spec['empty'] ?? 'Nothing here yet');
    }
}
