<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Support\CloudBillLinks;
use App\Filament\Support\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Modules\Billing\Application\Invoices;
use Modules\Billing\Application\Spend;
use Modules\Billing\Domain\BillingProfile;
use Throwable;

/**
 * An organization's billing from CloudBill on its admin page (docs/ADMIN_PLAN.md §7.4): its latest invoices, or what
 * it has spent this month so far, by resource. Read when the tab opens; CloudBill stays the source.
 */
class OrganizationBillingTable extends TableWidget
{
    /** organization.invoices | organization.spend */
    public string $scope = '';

    public string $ownerId = '';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public ?string $failure = null;

    public function table(Table $table): Table
    {
        $invoices = $this->scope === 'organization.invoices';

        return $table->heading(null)->records(fn (): array => $this->rows())->paginated(false)
            ->emptyStateHeading(fn (): string => $this->failure ?? ($invoices ? 'No invoices yet' : 'Nothing spent this month yet'))
            ->recordUrl($invoices ? fn (array $record): string => CloudBillLinks::invoice($record['id']) : null, shouldOpenInNewTab: true)
            ->columns($invoices ? [
                TextColumn::make('number')->label('Invoice')->weight('semibold')->placeholder('Draft')->description(fn (array $record): string => ucfirst(str_replace('_', ' ', (string) $record['kind']))),
                TextColumn::make('issue_date')->label('Issued')->placeholder('—'),
                TextColumn::make('total')->label('Total')->alignEnd()->fontFamily('mono'),
                TextColumn::make('amount_due')->label('Due')->alignEnd()->fontFamily('mono'),
                TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    'paid' => 'success', 'open', 'overdue' => 'warning', 'void' => 'gray', default => 'gray'
                }),
            ] : [
                TextColumn::make('name')->label('Resource')->weight('semibold')->description(fn (array $record): string => $record['kind']),
                TextColumn::make('parts')->label('Parts')->wrap(),
                TextColumn::make('amount')->label('This month so far')->alignEnd()->fontFamily('mono'),
            ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $profile = BillingProfile::query()->where('organization_id', $this->ownerId)->first();
        if ($profile?->cloudbill_billing_account_id === null) {
            $this->failure = 'Billing is not set up for this organization yet.';

            return [];
        }
        try {
            return $this->scope === 'organization.invoices' ? $this->invoices($profile) : $this->spend($profile);
        } catch (Throwable $exception) {
            report($exception);
            $this->failure = 'CloudBill could not be reached. Try again in a moment.';

            return [];
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function invoices(BillingProfile $profile): array
    {
        $rows = [];
        foreach (app(Invoices::class)->list($profile, limit: 25)['data'] as $i) {
            $rows[(string) $i['id']] = ['id' => (string) $i['id'], 'number' => $i['number'], 'kind' => (string) ($i['kind'] ?? 'invoice'), 'issue_date' => $i['issue_date'],
                'total' => Money::format($i['total']['amount'], $i['total']['currency']), 'amount_due' => Money::format($i['amount_due']['amount'] ?? '0', $i['total']['currency']), 'status' => (string) $i['status']];
        }

        return $rows;
    }

    /** @return array<string, array<string, mixed>> */
    private function spend(BillingProfile $profile): array
    {
        $rows = [];
        $spend = app(Spend::class)->of($profile);
        foreach ($spend['resources'] as $r) {
            $rows[$r['id']] = ['name' => $r['name'] ?? $r['id'], 'kind' => ucfirst($r['kind']), 'amount' => Money::format($r['amount']['amount'], $r['amount']['currency']),
                'parts' => implode(', ', array_map(static fn (array $p): string => str_replace('_', ' ', $p['part']).' '.$p['amount'], $r['parts']))];
        }
        if ($rows !== []) {
            $rows['_total'] = ['name' => 'Total', 'kind' => 'This month so far', 'amount' => Money::format($spend['total']['amount'], $spend['total']['currency']), 'parts' => ''];
        }

        return $rows;
    }
}
