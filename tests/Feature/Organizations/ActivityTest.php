<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\Activity;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Project;

/* Organization → Activity: who did what (people only; never secrets), for owners and admins. */

beforeEach(function (): void {
    Notification::fake();
    $this->owner = User::factory()->create(['name' => 'Asha'])->fresh();
    $this->org = app(OrganizationService::class)->create($this->owner, 'Globex');
    $this->base = "/api/v1/organizations/{$this->org->id}";
});

it('records what members do, with what changed, newest first', function (): void {
    Activity::query()->delete();   // creating the organization itself
    $this->actingAs($this->owner, 'sanctum');
    $project = $this->postJson("{$this->base}/projects", ['name' => 'Website'])->assertCreated()->json('data.id');
    $this->patchJson("{$this->base}/projects/{$project}", ['name' => 'Web shop'])->assertOk();
    $token = $this->postJson("{$this->base}/api-tokens", ['name' => 'CI', 'abilities' => ['resources:read'], 'expires_in_days' => 30])->assertCreated()->json('data.id');

    $rows = $this->getJson("{$this->base}/activity")->assertOk()->json('data');
    expect(array_map(fn (array $r): string => "{$r['actor']} {$r['action']} {$r['type']} {$r['item']}", $rows))->toBe([
        'Asha created API token CI', 'Asha changed project Web shop', 'Asha created project Website',
    ])->and($rows[1]['changes']['name'])->toBe(['Website', 'Web shop']);
    $this->getJson("{$this->base}/activity?type=project")->assertJsonCount(2, 'data')->assertJsonPath('types', ['API token', 'project']);

    // Background work (no person) isn't recorded.
    auth()->forgetGuards();
    Project::query()->whereKey($project)->update(['name' => 'Silent']);
    Project::query()->findOrFail($project)->forceFill(['name' => 'Also silent'])->save();
    expect(Activity::query()->count())->toBe(3);
});

it('shows the activity to owners and admins only', function (): void {
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org->id, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member, 'sanctum')->getJson("{$this->base}/activity")->assertForbidden();
    $this->actingAs(User::factory()->create()->fresh(), 'sanctum');
    auth()->forgetGuards();
});

it('keeps a year', function (): void {
    Activity::query()->create(['organization_id' => $this->org->id, 'actor_type' => 'user', 'actor_name' => 'Asha', 'action' => 'created', 'subject_type' => 'project',
        'subject_id' => 'x', 'subject_label' => 'Old', 'created_at' => now()->subYear()->subDay()]);
    $this->artisan('model:prune', ['--model' => [Activity::class]])->assertSuccessful();
    expect(Activity::query()->where('subject_label', 'Old')->exists())->toBeFalse();
});
