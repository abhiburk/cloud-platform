<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Support\TicketResource;
use App\Models\Staff;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Organization;
use Modules\Support\Domain\Ticket;
use Throwable;

/**
 * The admin's top-bar search (docs/ADMIN_PLAN.md §7.8; ⌘K): pages of the menu by name or group, organizations (name, account number, owner email), machines
 * (name, public or private IP), tickets (T-number or subject) and invoices (number, from CloudBill), each only for
 * staff whose role sees it.
 */
final class AdminSearch implements GlobalSearchProvider
{
    /** Pages the search modal suggests first, before anything is typed (if this staff member's menu has them). */
    public const array SUGGESTED = ['Organizations', 'Tickets', 'Machines', 'Quota requests', 'Compute plans', 'Storage plans', 'Team', 'Dashboard'];

    private const int LIMIT = 5;

    public function getResults(string $query): ?GlobalSearchResults
    {
        $query = trim($query);
        $staff = auth('staff')->user();
        if (mb_strlen($query) < 2 || ! $staff instanceof Staff) {
            return null;
        }
        $like = '%'.addcslashes($query, '%_\\').'%';
        $results = GlobalSearchResults::make();
        $results->category('Pages', $this->pages($query));
        if ($staff->role->sees('Customers')) {
            $results->category('Organizations', $this->organizations($like));
            $results->category('Machines', $this->machines($query, $like));
        }
        if ($staff->role->sees('Support')) {
            $results->category('Tickets', $this->tickets($query, $like));
        }
        if ($staff->role->sees('Billing') || $staff->role->sees('Customers')) {
            $results->category('Invoices', $this->invoices($query));
        }

        return $results;
    }

    /**
     * Menu items whose name (or group) matches: the menu this staff member sees, so only screens they may open. An
     * empty query gives the first 8 (the search modal's suggestions).
     *
     * @return list<GlobalSearchResult>
     */
    public function pages(string $query): array
    {
        $found = [];
        foreach (Filament::getNavigation() as $group) {
            $items = $group->getItems();
            foreach ($items instanceof Arrayable ? $items->toArray() : $items as $item) {
                if (! $item instanceof NavigationItem) {
                    continue;
                }
                $text = static fn (mixed $v): string => $v instanceof Htmlable ? strip_tags($v->toHtml()) : (is_string($v) ? $v : '');
                $label = $text($item->getLabel());
                $groupLabel = $text($group->getLabel());
                $url = $item->getUrl();
                if ($url === null || $url === '#' || (mb_stripos($label, $query) === false && mb_stripos($groupLabel, $query) === false)) {
                    continue;
                }
                $found[] = new GlobalSearchResult($label, $url, $groupLabel === '' ? [] : ['In' => $groupLabel]);
            }
        }

        if ($query === '') {   // suggestions: the everyday pages first, then the menu's order
            $rank = static fn (GlobalSearchResult $r): int => ($i = array_search(is_string($r->title) ? $r->title : '', self::SUGGESTED, true)) === false ? PHP_INT_MAX : $i;
            usort($found, static fn (GlobalSearchResult $a, GlobalSearchResult $b): int => $rank($a) <=> $rank($b));
        }

        return array_slice($found, 0, 8);
    }

    /** @return list<GlobalSearchResult> */
    private function organizations(string $like): array
    {
        return array_values(Organization::query()
            ->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('account_number', 'ilike', $like)
                ->orWhereIn('id', fn ($members) => $members->select('organization_id')->from('organization_members')->where('role', 'owner')
                    ->whereIn('user_id', fn ($users) => $users->select('id')->from('users')->where('email', 'ilike', $like))))
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->map(fn (Organization $o): GlobalSearchResult => new GlobalSearchResult($o->name, OrganizationResource::getUrl('view', ['record' => $o]), ['Account' => (string) ($o->account_number ?? '—')]))
            ->all());
    }

    /** @return list<GlobalSearchResult> */
    private function machines(string $query, string $like): array
    {
        $found = Machine::query()->with('region')->whereNull('destroyed_at')
            ->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('public_ip', $query)->orWhere('private_ip', $query)->orWhere('public_ip', 'like', $query.'%'))
            ->latest()->limit(self::LIMIT)->get();
        $organizations = Organization::query()->whereIn('id', $found->pluck('organization_id'))->pluck('name', 'id');

        return array_values($found->map(fn (Machine $m): GlobalSearchResult => new GlobalSearchResult($m->name, OrganizationResource::getUrl('view', ['record' => $m->organization_id]),
            array_filter(['Organization' => $organizations[$m->organization_id] ?? null, 'IP' => $m->public_ip ?? $m->private_ip, 'Region' => $m->region->name, 'Status' => $m->status->value])))
            ->all());
    }

    /** @return list<GlobalSearchResult> */
    private function tickets(string $query, string $like): array
    {
        $number = preg_match('/^(?:T-?)?(\d+)$/i', $query, $m) === 1 ? (int) $m[1] : null;

        return array_values(Ticket::query()->with('organization')
            ->where(fn (Builder $q) => $q->where('subject', 'ilike', $like)->when($number !== null, fn (Builder $n) => $n->orWhere('number', $number)))
            ->latest()->limit(self::LIMIT)->get()
            ->map(fn (Ticket $t): GlobalSearchResult => new GlobalSearchResult("{$t->reference()} · {$t->subject}", TicketResource::getUrl('view', ['record' => $t]),
                ['Organization' => $t->organization->name, 'Status' => str_replace('_', ' ', $t->status)]))
            ->all());
    }

    /**
     * Invoices by number from CloudBill, only for an invoice-like query (letters, a dash, digits), mapped to their
     * organization; nothing when CloudBill can't be reached.
     *
     * @return list<GlobalSearchResult>
     */
    private function invoices(string $query): array
    {
        if (preg_match('/^[A-Za-z]{0,10}[-\/]?\d{3,}[\w\-\/]*$/', $query) !== 1) {
            return [];
        }
        try {
            $found = app(CloudBillClient::class)->get('invoices', ['q' => $query, 'limit' => self::LIMIT, 'sort' => '-id'])['data'] ?? [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
        $results = [];
        foreach (is_array($found) ? $found : [] as $i) {
            if (! is_array($i) || ($i['status'] ?? 'draft') === 'draft' || ! is_string($i['id'] ?? null)) {
                continue;
            }
            $organization = BillingProfile::query()->where('cloudbill_billing_account_id', $i['billing_account_id'] ?? '')->value('organization_id');
            $results[] = new GlobalSearchResult((string) ($i['number'] ?? $i['id']), CloudBillLinks::invoice($i['id']),
                array_filter(['Organization' => $organization === null ? null : Organization::query()->whereKey($organization)->value('name'),
                    'Total' => isset($i['total']) ? Money::format($i['total'], (string) ($i['currency'] ?? '')) : null, 'Status' => (string) $i['status']]));
        }

        return $results;
    }
}
