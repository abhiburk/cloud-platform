<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations;

use App\Filament\Resources\Support\TicketResource;
use App\Filament\Support\CloudBillLinks;
use Carbon\CarbonImmutable;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Modules\Organizations\Domain\Organization;
use Modules\Support\Domain\Ticket;

/**
 * The Organization page's tabs beyond the overview (canvas "Organization detail"): its resources, its billing as
 * CloudBill reports it, its tickets and its orders. Lists only; actions stay on their own screens.
 */
final class OrganizationTabs
{
    private const array STATUS_COLORS = ['running' => 'success', 'ready' => 'success', 'attached' => 'success', 'implemented' => 'success', 'active' => 'success',
        'paid' => 'success', 'received' => 'success', 'failed' => 'danger', 'stopped' => 'gray', 'overdue' => 'danger', 'void' => 'gray', 'pending' => 'warning', 'requested' => 'warning', 'open' => 'warning', 'waiting on customer' => 'info', 'resolved' => 'gray'];

    /** Machines, volumes and networks that still exist (the tab's badge). */
    public static function resourceCount(Organization $o): int
    {
        return count(self::resourceRows($o));
    }

    public static function resources(): Component
    {
        return self::table('resources', fn (Organization $o): array => self::resourceRows($o), [
            'Name' => 'name', 'Kind' => 'kind', 'Region' => 'region', 'Status' => 'status', 'Created' => 'created',
        ], 'No machines, volumes or networks.');
    }

    /** @return list<Component> */
    public static function billing(): array
    {
        $snapshot = static fn (Organization $o): BillingSnapshot => BillingSnapshot::of($o->id);
        $card = static fn (string $name, string $label, callable $value, ?callable $hint = null): Section => Section::make()->compact()->schema([
            TextEntry::make($name)->label($label)->state(fn (Organization $o): string => $value($snapshot($o)))->size(TextSize::Large)->weight('semibold')->fontFamily('mono')
                ->helperText($hint === null ? null : fn (Organization $o): string => $hint($snapshot($o))),
        ]);

        return [
            TextEntry::make('billing_source')->hiddenLabel()->color('gray')
                ->state(fn (Organization $o): string => $snapshot($o)->isSetUp() ? 'Read from CloudBill at '.$snapshot($o)->at->timezone(config()->string('app.timezone'))->format('H:i').' · reload the page to refresh' : 'Billing is not set up yet: CloudBill has no account for this organization.')
                ->url(fn (Organization $o): string => CloudBillLinks::customer($o->getAttribute('cloudbill_customer_id')), shouldOpenInNewTab: true),
            Grid::make(['default' => 1, 'md' => 2, 'xl' => 4])->schema([
                $card('wallet_now', 'Wallet', fn (BillingSnapshot $s): string => $s->walletValue(), fn (BillingSnapshot $s): string => $s->walletHint()),
                $card('trial_left', 'Trial credit left', fn (BillingSnapshot $s): string => $s->trialValue()),
                $card('spend_now', 'Not billed yet', fn (BillingSnapshot $s): string => $s->spendValue(), fn (): string => 'Before tax, since the last invoice'),
                $card('collections_now', 'Collections', fn (BillingSnapshot $s): string => $s->collections(), fn (BillingSnapshot $s): string => $s->profile->enforcement_reason ?? 'Nothing overdue reported'),
            ])->visible(fn (Organization $o): bool => $snapshot($o)->isSetUp()),
            Grid::make(1)->schema([
                Section::make('Latest invoices')->description('Newest first; open CloudBill for payments and credit notes.')->schema([
                    self::table('invoices_now', fn (Organization $o): array => $snapshot($o)->invoiceRows(),
                        ['Number' => 'number', 'Kind' => 'kind', 'Issued' => 'date', 'Total' => 'total', 'Status' => 'status'],
                        'No invoices yet (or CloudBill could not be reached).'),
                ]),
                Section::make('Subscriptions')->description('What is billed now, and its spend since the last invoice.')->schema([
                    self::table('subscriptions_now', fn (Organization $o): array => $snapshot($o)->subscriptionRows(),
                        ['Name' => 'name', 'Kind' => 'kind', 'Billing' => 'billing', 'So far' => 'so_far'],
                        'Nothing billed right now.'),
                ]),
            ])->visible(fn (Organization $o): bool => $snapshot($o)->isSetUp()),
        ];
    }

    public static function tickets(): Component
    {
        return self::table('tickets', fn (Organization $o): array => array_values(Ticket::query()->where('organization_id', $o->id)->latest('last_message_at')->limit(20)->get()
            ->map(fn (Ticket $t): array => ['number' => 'T-'.$t->number, 'subject' => $t->subject, 'priority' => ucfirst($t->priority),
                'status' => str_replace('_', ' ', $t->status), 'last' => self::when($t->last_message_at), 'url' => TicketResource::getUrl('view', ['record' => $t])])->all()),
            ['Ticket' => 'number', 'Subject' => 'subject', 'Priority' => 'priority', 'Status' => 'status', 'Last message' => 'last'], 'No tickets.');
    }

    public static function orders(): Component
    {
        // shortcut: reads the order tables directly, as Subscriptions does; move behind contracts if those modules leave this database.
        return self::table('orders', function (Organization $o): array {
            $rows = [];
            foreach ([['machine_addons', 'Machine add-on'], ['service_subscriptions', 'Account service'], ['service_orders', 'One-time service']] as [$table, $kind]) {
                foreach (DB::table($table)->where('organization_id', $o->id)->latest()->limit(10)->get(['name', 'status', 'created_at']) as $r) {
                    $rows[] = ['name' => (string) $r->name, 'kind' => $kind, 'status' => (string) $r->status, 'created' => self::when($r->created_at), 'sort' => (string) $r->created_at];
                }
            }
            usort($rows, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));

            return $rows;
        }, ['Order' => 'name', 'Kind' => 'kind', 'Status' => 'status', 'Ordered' => 'created'], 'No add-ons or services ordered.');
    }

    /** @return list<array<string, string>> machines, volumes and networks that still exist, newest first */
    private static function resourceRows(Organization $o): array
    {
        $rows = [];
        foreach (['machines' => ['Machine', 'destroyed_at'], 'volumes' => ['Volume', 'removed_at'], 'networks' => ['Network', 'removed_at']] as $table => [$kind, $gone]) {
            // shortcut: reads the resource tables directly, as Spend does; move behind contracts if those modules leave this database.
            $found = DB::table($table)->leftJoin('catalog_regions', 'catalog_regions.id', '=', "{$table}.region_id")->where("{$table}.organization_id", $o->id)
                ->whereNull("{$table}.{$gone}")->latest("{$table}.created_at")->limit(50)->get(["{$table}.name", "{$table}.status", "{$table}.created_at", 'catalog_regions.name as region']);
            foreach ($found as $r) {
                $rows[] = ['name' => (string) $r->name, 'kind' => $kind, 'region' => (string) ($r->region ?? '—'), 'status' => (string) $r->status, 'created' => self::when($r->created_at), 'sort' => (string) $r->created_at];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));

        return $rows;
    }

    /**
     * A read-only table (Filament's repeatable entry as a table) over rows the callback returns.
     *
     * @param  callable(Organization): list<array<string, string|HtmlString>>  $rows
     * @param  array<string, string>  $columns  heading => row key
     */
    private static function table(string $name, callable $rows, array $columns, string $empty): RepeatableEntry
    {
        $keys = array_values($columns);

        // A row's `url` makes its first cell a link (Filament renders an Htmlable state as HTML; text is escaped).
        $linked = static fn (array $row): array => isset($row['url'], $row[$keys[0]])
            ? [...$row, $keys[0] => new HtmlString('<a href="'.e($row['url']).'"'.(str_starts_with($row['url'], route('filament.admin.cloudbill')) ? ' target="_blank" rel="noopener"' : '')
                .' class="font-semibold text-primary-600 hover:underline dark:text-primary-400">'.e($row[$keys[0]]).'</a>')]
            : $row;

        return RepeatableEntry::make($name)->hiddenLabel()->state(fn (Organization $o): array => array_map($linked, $rows($o)))->placeholder($empty)
            ->table(array_map(static fn (string $heading): TableColumn => TableColumn::make($heading), array_keys($columns)))
            ->schema(array_map(static fn (string $key, int $i): TextEntry => match (true) {
                $key === 'status' => TextEntry::make($key)->badge()->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                $i === 0 => TextEntry::make($key)->weight('semibold'),
                default => TextEntry::make($key),
            }, $keys, array_keys($keys)));
    }

    private static function when(mixed $at): string
    {
        return $at === null ? '—' : CarbonImmutable::parse($at)->timezone(config()->string('app.timezone'))->format('j M Y, H:i');
    }
}
