<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

/**
 * "From the cloud" on a product's create form, like Import zones for regions: choose a connection, then one of its
 * offerings; its specs fill the form and are locked (they are the cloud's), and on save the product is made available
 * with that offering in every region of the connection. Left empty: the product is made by hand, as before.
 */
final class FromCloud
{
    /**
     * @param  Closure(Get): InventoryKind  $kind  the offerings to list (may depend on the form, e.g. a network type's kind)
     * @param  Closure(InventoryItem, Set): bool  $fill  fills the form from the offering; true when it set specs to lock
     * @param  (Closure(InventoryItem, Get): bool)|null  $usable  the offerings that fit this product
     */
    public static function section(Closure $kind, Closure $fill, ?Closure $usable = null, string $describe = 'name'): Section
    {
        $items = static function (Get $get) use ($kind, $usable): array {
            $id = $get('cloud_connection_id');
            $connection = is_string($id) && $id !== '' ? Connection::query()->with('provider')->whereKey($id)->first() : null;
            if ($connection === null) {
                return [];
            }
            try {
                $all = app(Connections::class)->inventory($connection, $kind($get));
            } catch (Throwable) {
                return [];
            }

            return array_values(array_filter($all, static fn (InventoryItem $i): bool => $usable === null || $usable($i, $get)));
        };

        return Section::make('From the cloud')->columnSpanFull()->columns(2)->compact()->visibleOn('create')
            ->description('Choose the offering this is in your cloud: its specs fill in and lock, and it becomes available in every region of that connection. Or leave it empty and fill the form by hand.')
            ->schema([
                Select::make('cloud_connection_id')->label('Connection')->native(false)->live()
                    ->options(fn (): array => Connection::query()->where('status', 'connected')->orderBy('name')->pluck('name', 'id')->all())
                    ->afterStateUpdated(function (Set $set): void {
                        $set('cloud_offering_id', null);
                        $set('cloud_locked', false);
                    }),
                Select::make('cloud_offering_id')->label('Cloud offering')->native(false)->searchable()->live()
                    ->disabled(fn (Get $get): bool => blank($get('cloud_connection_id')))
                    ->options(fn (Get $get): array => collect($items($get))->mapWithKeys(fn (InventoryItem $i): array => [$i->id => self::label($i)])->all())
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set) use ($items, $fill): void {
                        $item = collect($items($get))->firstWhere('id', $state);
                        $set('cloud_locked', $item !== null && $fill($item, $set));
                    }),
                Hidden::make('cloud_locked')->default(false),
            ]);
    }

    /** Whether a spec came from the chosen offering (then it can't be changed here). */
    public static function locked(Get $get): bool
    {
        return (bool) $get('cloud_locked');
    }

    /**
     * Takes the connection and offering out of the form's data, for {@see self::mapAfterCreate()}.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array{0: ?string, 1: ?string}}
     */
    public static function pull(array $data): array
    {
        $pick = [$data['cloud_connection_id'] ?? null, $data['cloud_offering_id'] ?? null];
        unset($data['cloud_connection_id'], $data['cloud_offering_id'], $data['cloud_locked']);

        return [$data, [is_string($pick[0]) ? $pick[0] : null, is_string($pick[1]) ? $pick[1] : null]];
    }

    /**
     * Makes a product just created available with its offering in every region of the connection, and says where.
     *
     * @param  array{0: ?string, 1: ?string}  $pick
     */
    public static function mapAfterCreate(Model $product, array $pick): void
    {
        [$connection, $offering] = $pick;
        if ($connection === null || $offering === null) {
            return;
        }
        $regions = ProductAvailability::of($product)->mapEverywhere($connection, $offering);
        Notification::make()->success()->title($regions === 0 ? 'No region of that connection lists it yet: choose its offering per region on the product\'s page.'
            : "Available in {$regions} region".($regions === 1 ? '' : 's').' of the connection')->send();
    }

    /**
     * Creates the product from the form's data (a create action's `using`), then makes it available with the chosen offering.
     *
     * @param  string  $model  the resource's model class (as a create action's `using` gives it)
     * @param  array<string, mixed>  $data
     */
    public static function create(string $model, array $data): Model
    {
        if (! is_subclass_of($model, Model::class)) {
            throw new \LogicException("{$model} is not a model.");
        }
        [$data, $pick] = self::pull($data);
        $record = $model::query()->create($data);
        self::mapAfterCreate($record, $pick);

        return $record;
    }

    /** "2 GB" / "40 GB" → 2 / 40; null when not a number ("custom"). */
    public static function number(mixed $text): ?float
    {
        return is_string($text) && preg_match('/([\d.]+)/', $text, $m) === 1 ? (float) $m[1] : (is_numeric($text) ? (float) $text : null);
    }

    private static function label(InventoryItem $i): string
    {
        $cpu = $i->details['CPU'] ?? null;
        $specs = array_filter([is_numeric($cpu) ? "{$cpu} vCPU" : null, $i->details['Memory'] ?? null, $i->details['Size'] ?? null,
            $i->details['Type'] ?? null, $i->details['Zone'] ?? null], static fn (mixed $v): bool => filled($v));

        return $i->name.($specs === [] ? '' : ' · '.implode(' · ', $specs));
    }
}
