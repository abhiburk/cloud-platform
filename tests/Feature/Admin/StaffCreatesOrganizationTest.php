<?php

declare(strict_types=1);

use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Notifications\OrganizationSetUpForYou;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaTier;

/* Staff set up an organization for a customer (A3): its owner by email; someone new chooses a password from an email. */

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->staff = static fn (StaffRole $role) => Staff::query()->create(['name' => 'Asha', 'email' => "asha-{$role->value}@jeev.cloud", 'password' => 'a long staff password',
        'is_active' => true, 'role' => $role]);
});

it('creates the organization and an account for someone new, who chooses a password (confirming the email)', function (): void {
    Notification::fake();
    $this->actingAs(($this->staff)(StaffRole::Operations), 'staff');
    $tier = QuotaTier::query()->where('is_default', false)->orderBy('sort')->firstOrFail();

    Livewire::test(ListOrganizations::class)->callAction('create', data: ['organization' => 'Globex Labs', 'owner_name' => 'Rahul Mehta',
        'owner_email' => 'Rahul@Globex.in', 'tier' => $tier->id])->assertHasNoActionErrors();

    $owner = User::query()->where('email', 'rahul@globex.in')->sole();
    $org = Organization::query()->where('name', 'Globex Labs')->sole();
    expect($owner->hasVerifiedEmail())->toBeFalse()->and($org->members()->where('user_id', $owner->id)->value('role')?->value)->toBe('owner')
        ->and($org->account_number)->not->toBeNull()->and(app(Quotas::class)->tier($org->id)->id)->toBe($tier->id);

    $link = null;
    Notification::assertSentTo($owner, OrganizationSetUpForYou::class, function (OrganizationSetUpForYou $n) use ($owner, &$link): bool {
        $mail = $n->toMail($owner);
        $link = $mail->actionUrl;

        return str_contains((string) $mail->subject, 'Globex Labs') && str_contains($link, '/reset-password?token=');
    });
    parse_str((string) parse_url((string) $link, PHP_URL_QUERY), $q);
    $spa = ['Referer' => 'http://cloud-platform.test/', 'Accept' => 'application/json'];
    $this->postJson('/auth/reset-password', ['token' => $q['token'], 'email' => 'rahul@globex.in', 'password' => 'a brand new long password',
        'password_confirmation' => 'a brand new long password'], $spa)->assertOk();
    expect($owner->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('makes someone with an account the owner, with a note to sign in', function (): void {
    Notification::fake();
    $existing = User::factory()->create(['email' => 'asha@initech.in']);
    $this->actingAs(($this->staff)(StaffRole::Admin), 'staff');
    Livewire::test(ListOrganizations::class)->callAction('create', data: ['organization' => 'Initech', 'owner_name' => 'ignored',
        'owner_email' => 'asha@initech.in', 'tier' => QuotaTier::query()->value('id')])->assertHasNoActionErrors();
    expect(User::query()->where('email', 'asha@initech.in')->count())->toBe(1)
        ->and(Organization::query()->where('name', 'Initech')->sole()->members()->where('user_id', $existing->id)->exists())->toBeTrue();
    Notification::assertSentTo($existing, OrganizationSetUpForYou::class, fn (OrganizationSetUpForYou $n): bool => str_ends_with((string) $n->toMail($existing)->actionUrl, '/sign-in'));
});

it('is only for admin and operations staff', function (): void {
    $this->actingAs(($this->staff)(StaffRole::Support), 'staff');
    Livewire::test(ListOrganizations::class)->assertActionHidden('create');
});
