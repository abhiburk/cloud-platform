<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\Support\TicketResource;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineEvent;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Network\Domain\Network;
use Modules\Notifications\Domain\ChannelDelivery;
use Modules\Organizations\Domain\Member;
use Modules\Storage\Domain\Volume;
use Modules\Support\Domain\Ticket;

/**
 * The tables on record pages, by scope (as CloudBill's RelatedTables): what to query for an owner, the columns,
 * the default sort and where a row goes.
 */
final class RelatedTables
{
    private const array TONES = ['running' => 'success', 'ready' => 'success', 'attached' => 'success', 'implemented' => 'success', 'active' => 'success', 'done' => 'success',
        'failed' => 'danger', 'stopped' => 'gray', 'pending' => 'warning', 'requested' => 'warning', 'open' => 'warning', 'waiting_on_customer' => 'info', 'resolved' => 'gray',
        'removed' => 'gray', 'cancelled' => 'gray', 'ended' => 'gray', 'destroyed' => 'gray', 'provisioning' => 'info', 'creating' => 'info'];

    /** @return array{query: Closure(): Builder<covariant \Illuminate\Database\Eloquent\Model>, columns: list<TextColumn>, sort: string, url?: Closure|null, empty?: string, actions?: list<Action>, groups?: list<Group>, group?: Group|null} */
    public static function spec(string $scope, string $owner): array
    {
        return match ($scope) {
            'organization.members' => ['query' => fn (): Builder => Member::query()->with('user')->where('organization_id', $owner), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('user.name')->label('Name')->weight('semibold'), TextColumn::make('user.email')->label('Email')->copyable(),
                self::status('role'), self::date('created_at', 'Joined'),
            ]],
            'organization.machines' => ['query' => fn (): Builder => Machine::query()->with(['region', 'size'])->where('organization_id', $owner)->whereNull('destroyed_at'), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->weight('semibold')->searchable(), TextColumn::make('region.name')->label('Region'), TextColumn::make('size.name')->label('Size'),
                self::status('status'), TextColumn::make('public_ip')->label('Public IP')->fontFamily('mono')->placeholder('—'), self::date('created_at', 'Created'),
            ], 'empty' => 'No machines'],
            'organization.volumes' => ['query' => fn (): Builder => Volume::query()->with('region')->where('organization_id', $owner)->whereNull('removed_at'), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->weight('semibold')->searchable(), TextColumn::make('region.name')->label('Region'),
                TextColumn::make('size_gb')->label('Size')->suffix(' GB')->alignEnd(), self::status('status'), self::date('created_at', 'Created'),
            ], 'empty' => 'No volumes'],
            'organization.networks' => ['query' => fn (): Builder => Network::query()->with('region')->where('organization_id', $owner)->whereNull('removed_at'), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->weight('semibold'), TextColumn::make('region.name')->label('Region'), TextColumn::make('cidr')->label('CIDR')->fontFamily('mono'),
                self::status('status'), self::date('created_at', 'Created'),
            ], 'empty' => 'No networks'],
            // Clusters (docs/KUBERNETES.md): failed ones show their reason; nodes count as machines in Limits.
            'organization.kubernetes' => ['query' => fn (): Builder => KubernetesCluster::query()->with(['region', 'version', 'size'])->where('organization_id', $owner)->where('status', '!=', 'deleted'),
                'sort' => 'created_at', 'columns' => [
                    TextColumn::make('name')->weight('semibold')->fontFamily('mono')->searchable()->description(fn (KubernetesCluster $c): ?string => $c->failure_message),
                    TextColumn::make('version.name')->label('Version'), TextColumn::make('region.name')->label('Region'),
                    TextColumn::make('workers')->label('Nodes')->state(fn (KubernetesCluster $c): string => "{$c->control_nodes} control · {$c->workers} workers".($c->autoscaling ? " (auto {$c->min_workers}–{$c->max_workers})" : ''))
                        ->description(fn (KubernetesCluster $c): string => (string) $c->size->name),
                    self::status('status'), TextColumn::make('public_ip')->label('Public IP')->fontFamily('mono')->placeholder('—'), self::date('created_at', 'Created'),
                ], 'empty' => 'No Kubernetes clusters'],
            'organization.addons' => ['query' => fn (): Builder => MachineAddon::query()->with('machine')->where('organization_id', $owner), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->label('Add-on')->weight('semibold'), TextColumn::make('machine.name')->label('Machine')->placeholder('—'),
                self::status('status'), self::date('created_at', 'Ordered'),
            ], 'empty' => 'No add-ons'],
            'organization.services' => ['query' => fn (): Builder => ServiceSubscription::query()->where('organization_id', $owner), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->label('Service')->weight('semibold'), TextColumn::make('billing_cycle')->label('Billing')->formatStateUsing(fn (string $state): string => ucfirst($state)),
                self::status('status'), self::date('created_at', 'Ordered'),
            ], 'empty' => 'No account services'],
            'organization.one_time' => ['query' => fn (): Builder => ServiceOrder::query()->where('organization_id', $owner), 'sort' => 'created_at', 'columns' => [
                TextColumn::make('name')->label('Service')->weight('semibold'), TextColumn::make('quantity')->alignEnd(), self::status('status'), self::date('created_at', 'Ordered'),
            ], 'empty' => 'No one-time services'],
            'organization.tickets' => ['query' => fn (): Builder => Ticket::query()->where('organization_id', $owner), 'sort' => 'last_message_at',
                'url' => static fn (Ticket $record): string => TicketResource::getUrl('view', ['record' => $record]), 'columns' => [
                    TextColumn::make('number')->label('Ticket')->formatStateUsing(fn (int $state): string => "T-{$state}")->weight('semibold'), TextColumn::make('subject')->limit(60),
                    TextColumn::make('priority')->formatStateUsing(fn (string $state): string => ucfirst($state)), self::status('status'), self::date('last_message_at', 'Last message'),
                ], 'empty' => 'No tickets'],
            'organization.activity' => ['query' => fn (): Builder => MachineEvent::query()->whereIn('machine_id', Machine::query()->where('organization_id', $owner)->select('id')),
                'sort' => 'created_at', 'columns' => [
                    self::date('created_at', 'When'), TextColumn::make('machine_name')->label('Machine')
                        ->state(fn (MachineEvent $record): string => (string) Machine::query()->whereKey($record->machine_id)->value('name')),
                    TextColumn::make('action')->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state))), self::status('outcome'),
                    TextColumn::make('message')->limit(80)->placeholder('—'),
                ], 'empty' => 'Nothing happened yet'],
            'connection.regions' => ['query' => fn (): Builder => Region::query()->where('connection_id', $owner), 'sort' => 'sort', 'columns' => [
                TextColumn::make('name')->weight('semibold')->description(fn (Region $record): ?string => $record->location),
                TextColumn::make('code')->fontFamily('mono'), TextColumn::make('provider_zone_id')->label('Zone')->fontFamily('mono')->limit(24),
                TextColumn::make('is_enabled')->label('Offered')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No')->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('missing_at')->label('In the cloud')->badge()->state(fn (Region $record): string => $record->missing_at === null ? 'Present' : 'Gone')
                    ->color(fn (string $state): string => $state === 'Gone' ? 'danger' : 'gray'),
            ], 'empty' => 'No regions on this connection yet'],
            'region.services' => RegionServices::table($owner),
            'region.products' => RegionProducts::table($owner),
            'plan.regions' => ProductAvailability::plan(Size::query()->findOrFail($owner))->table(),
            'backup_plan.regions' => ProductAvailability::backupPlan(Extra::query()->where('kind', Extra::BACKUP_PLAN)->findOrFail($owner))->table(),
            'network_type.regions' => ProductAvailability::networkType(NetworkOffering::query()->findOrFail($owner))->table(),
            'image.regions' => ProductAvailability::image(Image::query()->findOrFail($owner))->table(),
            'volume_plan.regions' => ProductAvailability::volumePlan(VolumePlan::query()->findOrFail($owner))->table(),
            'storage_class.regions' => ProductAvailability::storageClass(Extra::query()->where('kind', Extra::VOLUME)->findOrFail($owner))->table(),
            'notification_channel.deliveries' => ['query' => fn (): Builder => ChannelDelivery::query()->where('notification_channel_id', $owner), 'sort' => 'created_at', 'columns' => [
                self::date('created_at', 'Sent'), TextColumn::make('recipient')->label('To')->fontFamily('mono'), TextColumn::make('template_key')->label('Message')->fontFamily('mono'),
                TextColumn::make('body')->label('Text')->limit(80)->wrap(), self::status('status'), TextColumn::make('error')->placeholder('—')->limit(60)->color('danger'),
            ], 'empty' => 'Nothing sent through this channel yet'],
            default => throw new InvalidArgumentException("Unknown related table {$scope}."),
        };
    }

    private static function status(string $name): TextColumn
    {
        $value = static fn (mixed $state): string => $state instanceof BackedEnum ? (string) $state->value : (string) $state;

        return TextColumn::make($name)->label(ucfirst($name))->badge()
            ->formatStateUsing(fn (mixed $state): string => ucfirst(str_replace('_', ' ', $value($state))))
            ->color(fn (mixed $state): string => self::TONES[$value($state)] ?? 'gray');
    }

    private static function date(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)->label($label)->dateTime('j M Y, H:i')->sortable();
    }
}
