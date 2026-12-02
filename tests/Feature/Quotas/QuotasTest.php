<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Events\BillingReady;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\QuotaAlerts;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Application\QuotaRequests;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaRequest;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaTier;
use Modules\Quotas\Domain\QuotaUnit;

/*
| App-level quotas (docs/QUOTAS.md) on a made-up resource, "backup storage" in GB, registered here the way a future
| Backups module would: the engine needs nothing new for it.
*/

beforeEach(function (): void {
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    [$this->mumbai, $this->pune] = [Region::query()->where('code', 'in-mum-1')->value('id'), Region::query()->where('code', 'in-pnq-1')->value('id')];
    $this->backups = [];    // [project id, region id, GB] already used
    app(QuotaRegistry::class)->register(new QuotaResource('backup.gb', 'Backup storage', 'GB of backups', QuotaUnit::Gigabytes, 'Backups', true,
        fn (string $org, ?string $project, ?string $region): int => (int) collect($this->backups)
            ->filter(fn (array $b) => ($project === null || $b[0] === $project) && ($region === null || $b[1] === $region))->sum(fn (array $b) => $b[2])));
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->project = DB::table('projects')->where('organization_id', $this->org)->value('id');
    $this->quotas = app(Quotas::class);
    $this->standard = QuotaTier::query()->where('code', 'standard')->sole();
    $this->standard->limits()->create(['resource' => 'backup.gb', 'limit' => 500]);
    $this->standard->limits()->create(['resource' => 'backup.gb', 'region_id' => $this->pune, 'limit' => 100]);
    $this->quotas->assignTier($this->org, $this->standard);
});

function refusal(Closure $check): ?string
{
    try {
        $check();

        return null;
    } catch (ValidationException $e) {
        return collect($e->errors())->flatten()->first();
    }
}

it('applies the lowest limit that applies: the organization\'s in total, the region\'s, the project\'s', function (): void {
    $this->backups = [[$this->project, $this->mumbai, 300], [$this->project, $this->pune, 80]];
    $check = fn (string $region, int $gb) => refusal(fn () => $this->quotas->check($this->org, $this->project, $region, ['backup.gb' => $gb], 'size_gb'));

    expect($check($this->mumbai, 120))->toBeNull()                    // 500 in total: 380 + 120
        ->and($check($this->mumbai, 121))->toBe("This would use 501 of your organization's 500 GB of backups. Ask for more under Organization → Limits.")
        ->and($check($this->pune, 21))->toBe('This would use 101 of the 100 GB of backups your organization can have in Pune 1. Ask for more under Organization → Limits.')
        ->and($check($this->pune, 20))->toBeNull()
        ->and(refusal(fn () => $this->quotas->check($this->org, $this->project, $this->pune, ['backup.gb' => 0], 'size_gb')))->toBeNull();   // nothing added: never refused

    $this->quotas->setProjectLimits($this->project, ['backup.gb' => 390]);
    expect($check($this->mumbai, 11))->toBe("This would use 391 of Default's 390 GB of backups.");
});

it('lets staff override the tier for one organization, in total or for a region, and go back to the tier', function (): void {
    $this->backups = [[$this->project, $this->pune, 100]];
    $this->quotas->setOverride($this->org, 'backup.gb', $this->pune, 250, 'Agreed');
    expect(refusal(fn () => $this->quotas->check($this->org, null, $this->pune, ['backup.gb' => 150], 'x')))->toBeNull()
        ->and($this->quotas->limits($this->org)['backup.gb'])->toMatchArray(['' => ['limit' => 500, 'source' => 'tier'], $this->pune => ['limit' => 250, 'source' => 'override']]);

    $this->quotas->setOverride($this->org, 'backup.gb', $this->pune, null);
    expect($this->quotas->limits($this->org)['backup.gb'][$this->pune]['source'])->toBe('tier');
});

it('only checks the project when moving between projects, since the organization\'s total does not change', function (): void {
    $this->backups = [[$this->project, $this->mumbai, 500]];
    expect(refusal(fn () => $this->quotas->check($this->org, $this->project, null, ['backup.gb' => 50], 'project_id', projectOnly: true)))->toBeNull();
});

it('starts new organizations on Starter and moves them to Standard once billing is ready, once', function (): void {
    $new = $this->postJson('/api/v1/organizations', ['name' => 'Initech'])->json('data.id');
    expect($this->quotas->tier($new)->code)->toBe('starter')->and($this->quotas->limit($new, 'compute.machines'))->toBe(3);

    BillingReady::dispatch($new);
    expect($this->quotas->tier($new)->code)->toBe('standard')->and($this->quotas->limit($new, 'compute.machines'))->toBe(10);
    BillingReady::dispatch($new);     // ready again later (after a suspension): Standard does not move up on its own
    expect($this->quotas->tier($new)->code)->toBe('standard');

    // The default can change; organizations already placed keep their tier.
    QuotaTier::query()->where('code', 'business')->sole()->forceFill(['is_default' => true])->save();
    expect(QuotaTier::query()->where('is_default', true)->pluck('code')->all())->toBe(['business'])->and($this->quotas->tier($new)->code)->toBe('standard');
});

it('shows every resource\'s use and limit, with regions that have their own and the tier', function (): void {
    $this->backups = [[$this->project, $this->pune, 40]];
    $data = $this->getJson("/api/v1/organizations/{$this->org}/quotas")->assertOk()->json('data');

    expect($data['tier'])->toBe(['code' => 'standard', 'name' => 'Standard'])
        ->and(collect($data['resources'])->pluck('key')->all())->toContain('compute.machines', 'compute.vcpus', 'compute.memory_gb', 'storage.disk_gb', 'storage.volumes',
            'storage.snapshots', 'storage.snapshot_gb', 'network.networks', 'network.public_ipv4', 'backup.gb')
        ->and(collect($data['resources'])->firstWhere('key', 'backup.gb'))->toMatchArray(['label' => 'Backup storage', 'unit' => 'gb', 'used' => 40, 'limit' => 500, 'source' => 'tier',
            'regions' => [['region_id' => $this->pune, 'region' => 'Pune 1', 'used' => 40, 'limit' => 100, 'source' => 'tier']]]);
});

it('lets admins cap a project, and members only see the caps', function (): void {
    $this->putJson("/api/v1/organizations/{$this->org}/projects/{$this->project}/quotas", ['limits' => [['resource' => 'backup.gb', 'limit' => 50], ['resource' => 'nope', 'limit' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('limits.1.resource');
    $rows = $this->putJson("/api/v1/organizations/{$this->org}/projects/{$this->project}/quotas", ['limits' => [['resource' => 'backup.gb', 'limit' => 50]]])->assertOk()->json('data');
    expect(collect($rows)->firstWhere('key', 'backup.gb')['project'])->toBe(['used' => 0, 'limit' => 50]);

    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->putJson("/api/v1/organizations/{$this->org}/projects/{$this->project}/quotas", ['limits' => [['resource' => 'backup.gb', 'limit' => null]]])->assertForbidden();
    $this->actingAs($member)->postJson("/api/v1/organizations/{$this->org}/quota-requests", ['resource' => 'backup.gb', 'requested_limit' => 900, 'reason' => 'Nightly backups'])->assertForbidden();
});

it('takes requests for more: one waiting at a time, above today\'s limit; staff approve or decline and the admins are told', function (): void {
    $ask = fn (int $limit) => $this->postJson("/api/v1/organizations/{$this->org}/quota-requests", ['resource' => 'backup.gb', 'requested_limit' => $limit, 'reason' => 'Nightly backups of 3 databases']);
    $ask(400)->assertUnprocessable()->assertJsonValidationErrors(['requested_limit' => "Ask for more than today's 500."]);
    $id = $ask(1000)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.current_limit', 500)->json('data.id');
    $ask(1200)->assertUnprocessable()->assertJsonValidationErrors('resource');      // one waiting already

    app(QuotaRequests::class)->approve(QuotaRequest::query()->findOrFail($id), 'Ops', 800, 'Up to 800 for now.');
    expect($this->quotas->limit($this->org, 'backup.gb'))->toBe(800)->and(QuotaRequest::query()->findOrFail($id)->status)->toBe('approved')
        ->and($this->owner->notifications()->latest()->first()->data)->toMatchArray(['title' => 'Your limit was raised', 'body' => 'You can now have up to 800 GB of backups. Up to 800 for now.']);
    app(QuotaRequests::class)->approve(QuotaRequest::query()->findOrFail($id), 'Ops');       // decided already: nothing changes
    expect($this->quotas->limit($this->org, 'backup.gb'))->toBe(800);

    $second = $ask(5000)->assertCreated()->json('data.id');
    app(QuotaRequests::class)->decline(QuotaRequest::query()->findOrFail($second), 'Ops', 'Let us talk first.');
    expect($this->owner->notifications()->get()->pluck('data.title')->all())->toContain('Your request for more GB of backups was declined');
    $third = $ask(900)->assertCreated()->json('data.id');
    $this->deleteJson("/api/v1/organizations/{$this->org}/quota-requests/{$third}")->assertOk()->assertJsonPath('data.status', 'withdrawn');
    expect($this->getJson("/api/v1/organizations/{$this->org}/quotas")->json('data.requests.0.status'))->toBe('withdrawn');
});

it('tells the admins at 80 % and at the limit, once each, and again after falling back', function (): void {
    $titles = fn () => $this->owner->notifications()->reorder('created_at')->get()->pluck('data.title')->filter(fn ($t) => str_contains((string) $t, 'backup'))->values()->all();
    $organization = Organization::query()->findOrFail($this->org);
    $alerts = app(QuotaAlerts::class);

    $this->backups = [[$this->project, $this->mumbai, 399]];
    $alerts->check($organization);
    expect($titles())->toBe([]);
    $this->backups = [[$this->project, $this->mumbai, 400]];
    $alerts->check($organization);
    $alerts->check($organization);
    expect($titles())->toBe(['You are using 400 of your 500 backup storage']);
    $this->backups = [[$this->project, $this->mumbai, 500]];
    $alerts->check($organization);
    expect($titles())->toHaveCount(2)->and($titles()[1])->toBe('You have reached your limit of 500 backup storage');

    $this->backups = [];      // fell back: re-armed
    $alerts->check($organization);
    $this->backups = [[$this->project, $this->mumbai, 450]];
    $alerts->check($organization);
    expect($titles())->toHaveCount(3);
});
