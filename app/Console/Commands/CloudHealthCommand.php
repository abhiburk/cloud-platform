<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Resources\Catalog\RegionResource;
use App\Filament\Resources\Infrastructure\ConnectionResource;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Notifications\StaffAlert;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\Catalog\Application\SalesReadiness;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;

/**
 * Cloud health (docs/ADMIN_PLAN.md §7.7): checks every active connection and re-reads what offered products use; tells
 * admins and operations when a connection goes down or comes back, and when an offering in use leaves the cloud.
 */
#[Signature('platform:cloud:health')]
#[Description('Check the cloud connections and the offerings products use; alert staff about changes')]
final class CloudHealthCommand extends Command
{
    public function handle(Connections $connections, SalesReadiness $readiness): int
    {
        $alerts = [];
        foreach (Connection::query()->with('provider')->where('is_active', true)->get() as $connection) {
            $was = $connection->status;
            $connections->forget($connection);   // fresh inventory: offerings removed in the cloud show now
            $ok = $connections->check($connection);
            $url = ConnectionResource::getUrl('view', ['record' => $connection], panel: 'admin');
            if ($was === 'connected' && ! $ok) {
                $alerts[] = new StaffAlert("{$connection->name} is not reachable", "The admin can't reach this cloud: ".($connection->refresh()->last_error ?? 'no answer').' Its regions can\'t create or change anything until it works again.', $url, 'danger');
            } elseif ($was === 'error' && $ok) {   // a first check (unchecked) is not news
                $alerts[] = new StaffAlert("{$connection->name} is connected again", 'The cloud answers again; its regions work as before.', $url, 'success');
            }
        }

        // Offerings in use that the cloud no longer has: alert once per newly gone one.
        $gone = $readiness->goneOfferings();
        $known = Cache::get('cloud.health.gone', []);
        $new = array_values(array_filter($gone, static fn (array $g): bool => ! in_array($g['key'], $known, true)));
        if ($new !== []) {
            $list = implode('; ', array_map(static fn (array $g): string => "{$g['kind']} {$g['product']} in {$g['region']}", array_slice($new, 0, 10)));
            $alerts[] = new StaffAlert(count($new) === 1 ? 'An offering in use left the cloud' : count($new).' offerings in use left the cloud',
                "Customers can't get these until each is mapped again: {$list}.", RegionResource::getUrl('index', panel: 'admin'), 'danger');
        }
        Cache::forever('cloud.health.gone', array_column($gone, 'key'));

        $staff = Staff::query()->where('is_active', true)->whereIn('role', [StaffRole::Admin->value, StaffRole::Operations->value])->get();
        foreach ($alerts as $alert) {
            Notification::send($staff, $alert);
        }
        $this->info(count($alerts).' alert(s) sent.');

        return self::SUCCESS;
    }
}
