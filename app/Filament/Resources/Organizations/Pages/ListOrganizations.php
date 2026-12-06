<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\StaffRole;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Application\StaffOnboarding;
use Modules\Quotas\Domain\QuotaTier;

class ListOrganizations extends ListRecords
{
    use DescribedList;

    protected static string $resource = OrganizationResource::class;

    /** New organization: staff set one up for a customer (its owner by email; someone new is emailed a password link). */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New organization')->icon(Heroicon::OutlinedPlus)
                ->visible(static fn (): bool => in_array(auth('staff')->user()?->role, [StaffRole::Admin, StaffRole::Operations], true))
                ->modalHeading('New organization')->modalDescription('For a customer who should not sign up themselves. Its owner is the person with this email: someone new gets an email to choose their password.')
                ->modalSubmitActionLabel('Create organization')
                ->schema([
                    TextInput::make('organization')->label('Organization name')->required()->maxLength(120),
                    TextInput::make('owner_name')->label('Owner\'s name')->required()->maxLength(120),
                    TextInput::make('owner_email')->label('Owner\'s email')->email()->required()->maxLength(320)
                        ->helperText(static fn (?string $state): string => filled($state) && User::query()->where('email', mb_strtolower(trim($state)))->exists()
                            ? 'This person has an account: they become the owner and get an email to sign in.' : 'Someone new gets an account and an email to choose their password.')->live(onBlur: true),
                    Select::make('tier')->label('Quota tier')->options(static fn (): array => QuotaTier::query()->orderBy('sort')->pluck('name', 'id')->all())
                        ->default(static fn (): ?string => QuotaTier::query()->where('is_default', true)->value('id'))->native(false)->required(),
                ])
                ->action(function (array $data, StaffOnboarding $onboarding): void {
                    $result = $onboarding->create((string) $data['organization'], (string) $data['owner_name'], (string) $data['owner_email'],
                        QuotaTier::query()->find((string) $data['tier']));
                    Notification::make()->success()->title("{$result['organization']->name} created")
                        ->body($result['new_user'] ? "An account was made for {$result['owner']->email}; they've been emailed a link to choose a password." : "{$result['owner']->email} is its owner and has been told.")->send();
                    $this->redirect(OrganizationResource::getUrl('view', ['record' => $result['organization']]));
                }),
        ];
    }

    /** @return array<string, Tab> quick views (canvas "Organizations list"), counted */
    public function getTabs(): array
    {
        $profiles = static fn (Closure $where): Builder => BillingProfile::query()->select('organization_id')->where($where);
        $views = [
            'setting_up' => ['Setting up', fn (Builder $query) => $query->whereNull('closed_at')->whereNotIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('onboarded_at')))],
            'funds' => ['Waiting for funds', fn (Builder $query) => $query->whereIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('onboarded_at')->where('ready_for_service', false)->where('readiness_reason', 'awaiting_top_up')))],
            'enforced' => ['Restricted or suspended', fn (Builder $query) => $query->whereIn('id', $profiles(fn (Builder $p) => $p->whereNotNull('restricted_at')->orWhereNotNull('suspended_at')))],
            'closing' => ['Closing', fn (Builder $query) => $query->whereNotNull('close_after')->whereNull('closed_at')],
        ];
        $tabs = ['all' => Tab::make('All')];
        foreach ($views as $key => [$label, $scope]) {
            $tabs[$key] = Tab::make($label)->modifyQueryUsing($scope)->badge(fn (): int => $scope(OrganizationResource::getModel()::query())->count());
        }

        return $tabs;
    }
}
