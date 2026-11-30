<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Organizations\Domain\Role;

/** Who is in the organization and with which role; read-only (members manage their team in the portal). */
class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label('Name'),
                TextColumn::make('user.email')->label('Email')->copyable(),
                TextColumn::make('role')->badge()->formatStateUsing(fn (Role $state): string => ucfirst($state->value)),
                TextColumn::make('created_at')->label('Joined')->dateTime('j M Y'),
            ]);
    }
}
