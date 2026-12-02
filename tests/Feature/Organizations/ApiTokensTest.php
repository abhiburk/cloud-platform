<?php

declare(strict_types=1);

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Organizations\Domain\Member;

/* API tokens (C4): one organization each, never more than the owner's role, only resources and billing. */

beforeEach(function (): void {
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->other = $this->postJson('/api/v1/organizations', ['name' => 'Initech'])->json('data.id');
    $this->tokens = "/api/v1/organizations/{$this->org}/api-tokens";
});

/** A request with only the bearer token (no portal session). */
function withBearer(string $token, string $method, string $uri, array $data = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->flushSession();

    return test()->withToken($token)->json($method, $uri, $data);
}

it('makes a token shown once, for one organization, with the access chosen', function (): void {
    $made = $this->postJson($this->tokens, ['name' => 'CI deploys', 'abilities' => ['resources:read'], 'expires_in_days' => 30])->assertCreated();
    $token = $made->json('data.plain_text_token');
    expect($token)->toContain('|cpt_')->and($made->json('data.abilities'))->toBe(['resources:read'])
        ->and($made->json('data.expires_at'))->not->toBeNull();
    expect($this->getJson($this->tokens)->json('data.0'))->not->toHaveKey('plain_text_token');

    $base = "/api/v1/organizations/{$this->org}";
    withBearer($token, 'GET', "{$base}/projects")->assertOk();
    withBearer($token, 'POST', "{$base}/projects", ['name' => 'Made by a token'])->assertForbidden();       // read only
    withBearer($token, 'GET', "{$base}/billing-contacts")->assertForbidden();                               // no billing access
    withBearer($token, 'GET', "/api/v1/organizations/{$this->other}/projects")->assertForbidden();          // another organization
    withBearer($token, 'GET', "{$base}/members")->assertForbidden()->assertJsonPath('code', 'token_not_allowed');
    withBearer($token, 'GET', "{$base}/api-tokens")->assertForbidden();                                     // tokens can't make tokens
    withBearer($token, 'GET', '/api/v1/me/notifications')->assertForbidden();
    withBearer($token, 'GET', '/api/v1/me')->assertOk();
    expect(PersonalAccessToken::query()->sole()->last_used_at)->not->toBeNull();

    $this->travel(31)->days();
    withBearer($token, 'GET', "{$base}/projects")->assertUnauthorized();
});

it('never gives a token more than its owner\'s role, and keeps up with role changes', function (): void {
    $member = User::factory()->create();
    $membership = Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member);
    $this->postJson($this->tokens, ['name' => 'Billing', 'abilities' => ['billing:read'], 'expires_in_days' => null])->assertUnprocessable()->assertJsonValidationErrors('abilities');
    $token = $this->postJson($this->tokens, ['name' => 'Ops', 'abilities' => ['resources:write'], 'expires_in_days' => null])->assertCreated()->json('data.plain_text_token');
    withBearer($token, 'POST', "/api/v1/organizations/{$this->org}/projects", ['name' => 'Ops'])->assertCreated();

    $membership->update(['role' => 'billing']);   // the new role can't change resources: neither can the token
    withBearer($token, 'POST', "/api/v1/organizations/{$this->org}/projects", ['name' => 'Ops 2'])->assertForbidden();
});

it('shows people their own tokens, owners and admins everyone\'s, and revokes them when a member leaves', function (): void {
    $member = User::factory()->create();
    $membershipId = Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member'])->id;
    $mine = $this->postJson($this->tokens, ['name' => 'Owner', 'abilities' => ['billing:read'], 'expires_in_days' => null])->json('data.id');
    $this->actingAs($member);
    $theirs = $this->postJson($this->tokens, ['name' => 'Member', 'abilities' => ['resources:read'], 'expires_in_days' => 7])->json('data.id');
    expect(array_column($this->getJson($this->tokens)->json('data'), 'id'))->toBe([$theirs]);
    $this->deleteJson("{$this->tokens}/{$mine}")->assertNotFound();

    $this->actingAs($this->owner);
    expect(array_column($this->getJson($this->tokens)->json('data'), 'name'))->toEqualCanonicalizing(['Owner', 'Member']);
    $this->deleteJson("/api/v1/organizations/{$this->org}/members/{$membershipId}")->assertNoContent();
    expect(PersonalAccessToken::query()->whereKey($theirs)->exists())->toBeFalse()
        ->and(PersonalAccessToken::query()->whereKey($mine)->exists())->toBeTrue();
    $this->deleteJson("{$this->tokens}/{$mine}")->assertNoContent();
});
