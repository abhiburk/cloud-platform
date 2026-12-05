<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Pages\Settings as SettingsPage;
use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Orders\AddonOrderResource;
use App\Filament\Resources\Orders\OneTimeOrderResource;
use App\Filament\Resources\Orders\ServiceOrderResource;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Quotas\QuotaRequestResource;
use App\Filament\Resources\Support\TicketResource;
use App\Models\StaffRole;
use Filament\Widgets\Widget;
use Modules\Billing\Domain\EnforcementDirective;
use Modules\Billing\Domain\KycCheck;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Notifications\Application\MailSettings;
use Modules\Notifications\Domain\Announcement;
use Modules\Quotas\Domain\QuotaRequest;
use Modules\Site\Application\Captcha;
use Modules\Support\Domain\Ticket;

/**
 * What needs the team, as in CloudBill's dashboard: only kinds with something waiting are listed, each linking to its
 * list; an empty list means all clear.
 */
class NeedsAttention extends Widget
{
    use Concerns\DashboardSpan;

    protected static function row(): array
    {
        return [NeedsAttention::class, ReadyToSell::class];
    }

    protected string $view = 'filament.widgets.needs-attention';

    protected static ?int $sort = 2;

    public function icon(): string
    {
        return 'heroicon-o-bell-alert';
    }

    public function heading(): string
    {
        return 'Needs attention';
    }

    public function description(): string
    {
        return 'Customers and orders waiting for the team, newest data on every load.';
    }

    public function allClear(): string
    {
        return 'Nothing is waiting for the team.';
    }

    /** @return list<array{label: string, hint: string, count: int, tone: string, icon: string, url: string}> */
    public function items(): array
    {
        $week = now()->subDays(7);
        $candidates = [
            ['Identity checks to review', 'Customers waiting to be verified', static fn (): int => KycCheck::query()->where('status', 'pending')->count(), 'warning', 'heroicon-o-identification',
                OrganizationResource::getUrl('index', ['filters' => ['identity_review' => ['isActive' => true]]])],
            ['Tickets past their target', 'The answer-by time has passed', static fn (): int => Ticket::query()->where('status', 'open')->where('respond_by', '<', now())->count(), 'danger', 'heroicon-o-lifebuoy', TicketResource::getUrl('index')],
            ['Tickets waiting for the team', 'Open, last message from the customer', static fn (): int => Ticket::query()->where('status', 'open')->count(), 'info', 'heroicon-o-chat-bubble-left-right', TicketResource::getUrl('index')],
            ['Quota requests', 'Customers asking for higher limits', static fn (): int => QuotaRequest::query()->where('status', 'pending')->count(), 'warning', 'heroicon-o-arrow-trending-up', QuotaRequestResource::getUrl('index')],
            ['Add-ons to set up', 'Ordered on a machine, needs the team', static fn (): int => MachineAddon::query()->where('status', 'pending')->count(), 'info', 'heroicon-o-wrench-screwdriver', AddonOrderResource::getUrl('index')],
            ['Account services to start', 'Subscribed, waiting for the team', static fn (): int => ServiceSubscription::query()->where('status', 'pending')->count(), 'info', 'heroicon-o-briefcase', ServiceOrderResource::getUrl('index')],
            ['One-time services to do', 'Ordered and not done yet', static fn (): int => ServiceOrder::query()->where('status', 'requested')->count(), 'info', 'heroicon-o-clipboard-document-check', OneTimeOrderResource::getUrl('index')],
            ['Failed machines (7 days)', 'The cloud could not create or change them', static fn (): int => Machine::query()->where('status', MachineStatus::Failed)->where('updated_at', '>=', $week)->count(), 'danger', 'heroicon-o-exclamation-triangle',
                OrganizationResource::getUrl('index')],
            ['Failed Kubernetes clusters (7 days)', 'Not created, or the cloud reports a problem', static fn (): int => KubernetesCluster::query()->whereIn('status', ['failed', 'alert'])
                ->where('updated_at', '>=', $week)->count(), 'danger', 'heroicon-o-cube-transparent', OrganizationResource::getUrl('index')],
            ['Terminations waiting', 'CloudBill asked; a person must confirm', static fn (): int => EnforcementDirective::query()->whereIn('status', ['awaiting_staff', 'deleting'])->count(), 'danger', 'heroicon-o-trash',
                OrganizationResource::getUrl('index', ['filters' => ['termination_waiting' => ['isActive' => true]]])],
            ['Announcements under way', 'Maintenance or incidents customers see now', static fn (): int => Announcement::query()->where('status', 'published')
                ->where('starts_at', '<=', now())->where('ends_at', '>', now())->count(), 'warning', 'heroicon-o-megaphone', AnnouncementResource::getUrl('index')],
        ];
        // Set-up gaps only admins can fix (Settings): emails that go nowhere, sign-ups without a robot check.
        if (auth('staff')->user()?->role === StaffRole::Admin) {
            $settings = SettingsPage::getUrl();
            $candidates[] = ['Emails are not being sent', 'The mail server is the log or test one: set up Email delivery', static fn (): int => ! app(MailSettings::class)->enabled()
                && in_array(config('mail.env_mailer'), ['log', 'array'], true) && app()->isProduction() ? 1 : 0, 'danger', 'heroicon-o-envelope', $settings];
            $candidates[] = ['Sign-ups have no robot check', 'Choose a captcha provider in Settings', static fn (): int => app(Captcha::class)->provider() === null && app()->isProduction() ? 1 : 0,
                'warning', 'heroicon-o-shield-exclamation', $settings];
        }
        $items = [];
        foreach ($candidates as [$label, $hint, $count, $tone, $icon, $url]) {
            $n = $count();
            if ($n > 0) {
                $items[] = ['label' => $label, 'hint' => $hint, 'count' => $n, 'tone' => $tone, 'icon' => $icon, 'url' => $url];
            }
        }

        return $items;
    }
}
