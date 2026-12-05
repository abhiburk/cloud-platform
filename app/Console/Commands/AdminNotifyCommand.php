<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Resources\Orders\AddonOrderResource;
use App\Filament\Resources\Orders\OneTimeOrderResource;
use App\Filament\Resources\Orders\ServiceOrderResource;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Quotas\QuotaRequestResource;
use App\Models\Staff;
use App\Notifications\StaffAlert;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineStatus;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Quotas\Domain\QuotaRequest;

/**
 * Tells staff in the admin's bell what needs them since the last check (as CloudBill's cloudbill:admin:notify): identity
 * checks, quota requests, orders to set up, failed machines, terminations to confirm. Only the staff whose role sees
 * that part of the admin; never history (the first run only sets the starting point). Tickets notify on their own.
 */
final class AdminNotifyCommand extends Command
{
    protected $signature = 'platform:admin:notify';

    protected $description = 'Tell staff in the admin about new work since the last check';

    private const string KEY = 'platform.admin_notify.since';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $since = Cache::get(self::KEY);
        Cache::forever(self::KEY, $now->getTimestamp());
        if (! is_int($since)) {
            $this->info('Starting point set.');

            return self::SUCCESS;
        }
        $from = CarbonImmutable::createFromTimestamp($since);
        $between = static fn (Builder $q, string $column = 'created_at'): Builder => $q->where($column, '>', $from)->where($column, '<=', $now);
        // [menu group that sees it, query, one, many, body, url, level]
        $checks = [
            ['Customers', $between(KycCheck::query()->where('status', 'pending')), 'identity check to review', 'identity checks to review', 'A customer is waiting to be verified before billing.',
                OrganizationResource::getUrl('index', ['filters' => ['identity_review' => ['isActive' => true]]]), 'warning'],
            ['Customers', $between(QuotaRequest::query()->where('status', 'pending')), 'quota request', 'quota requests', 'A customer asks for higher limits.', QuotaRequestResource::getUrl('index'), 'warning'],
            ['Orders', $between(MachineAddon::query()->where('status', 'pending')), 'add-on to set up', 'add-ons to set up', 'Ordered on a machine; it needs the team.', AddonOrderResource::getUrl('index'), 'info'],
            ['Orders', $between(ServiceSubscription::query()->where('status', 'pending')), 'account service to start', 'account services to start', 'A customer subscribed; it waits for the team.', ServiceOrderResource::getUrl('index'), 'info'],
            ['Orders', $between(ServiceOrder::query()->where('status', 'requested')), 'one-time service ordered', 'one-time services ordered', 'Ordered and waiting to be done.', OneTimeOrderResource::getUrl('index'), 'info'],
            ['Infrastructure', $between(Machine::query()->where('status', MachineStatus::Failed), 'updated_at'), 'machine failed', 'machines failed', 'The cloud could not create or change it.', OrganizationResource::getUrl('index'), 'danger'],
            ['Customers', $between(EnforcementDirective::query()->where('status', 'awaiting_staff')), 'termination to confirm', 'terminations to confirm', 'CloudBill asked to delete resources; a person must confirm.',
                OrganizationResource::getUrl('index', ['filters' => ['termination_waiting' => ['isActive' => true]]]), 'danger'],
        ];
        $staff = Staff::query()->where('is_active', true)->get();
        $sent = 0;
        foreach ($checks as [$group, $query, $one, $many, $body, $url, $level]) {
            $count = $query->count();
            if ($count === 0) {
                continue;
            }
            $to = $staff->filter(static fn (Staff $s): bool => $s->role->sees($group));
            Notification::send($to, new StaffAlert($count === 1 ? ucfirst("1 {$one}") : "{$count} {$many}", $body, $url, $level, byEmail: false));
            $sent += $to->count();
        }
        $this->info("{$sent} notification(s) sent.");

        return self::SUCCESS;
    }
}
