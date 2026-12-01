<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Site\Domain\Brand;

/* Profile (C1): account numbers, time zone, mobile, photo, signed-in devices, passkeys list. */

beforeEach(function (): void {
    $this->spa = ['Referer' => 'http://cloud-platform.test/', 'Accept' => 'application/json'];
    $this->user = User::factory()->create(['country_code' => 'IN', 'mobile' => '+919820012345'])->fresh();
});

it('gives every organization its own account number with the operator\'s prefix', function (): void {
    Brand::current()->forceFill(['account_number_prefix' => 'JC'])->save();
    $first = $this->actingAs($this->user)->postJson('/api/v1/organizations', ['name' => 'Globex'])->assertCreated()->json('data');
    $second = $this->actingAs($this->user)->postJson('/api/v1/organizations', ['name' => 'Initech'])->json('data');
    expect($first['account_number'])->toMatch('/^JC-\d{6}$/')->and($second['account_number'])->not->toBe($first['account_number']);
    $this->actingAs($this->user)->getJson('/api/v1/me')->assertJsonPath('data.current_organization.account_number', $second['account_number']);
});

it('keeps a time zone, country and mobile on the profile', function (): void {
    $this->actingAs($this->user)->getJson('/api/v1/me')->assertJsonPath('data.timezone', null);   // the browser's until chosen
    $this->actingAs($this->user)->patchJson('/api/v1/me', ['timezone' => 'Asia/Kolkata', 'country_code' => 'de', 'mobile' => null], $this->spa)
        ->assertOk()->assertJsonPath('data.timezone', 'Asia/Kolkata')->assertJsonPath('data.country_code', 'DE')->assertJsonPath('data.mobile', null);
    $this->actingAs($this->user)->patchJson('/api/v1/me', ['preferences' => ['hide_getting_started' => true]], $this->spa)->assertOk()->assertJsonPath('data.preferences.hide_getting_started', true)
        ->assertJsonPath('data.timezone', 'Asia/Kolkata');   // other fields untouched
    $this->actingAs($this->user)->patchJson('/api/v1/me', ['preferences' => ['anything' => true]], $this->spa)->assertUnprocessable();
    $this->actingAs($this->user)->patchJson('/api/v1/me', ['timezone' => 'Mars/Olympus'], $this->spa)->assertUnprocessable()->assertJsonValidationErrors('timezone');
    $this->actingAs($this->user)->patchJson('/api/v1/me', ['country_code' => 'IN', 'mobile' => null], $this->spa)->assertUnprocessable()->assertJsonValidationErrors('mobile');
});

it('stores a profile photo as a 256 px square and replaces or removes it', function (): void {
    Storage::fake('public');
    $url = $this->actingAs($this->user)->post('/api/v1/me/avatar', ['photo' => UploadedFile::fake()->image('me.jpg', 800, 600)], $this->spa)->assertOk()->json('data.avatar_url');
    $path = $this->user->fresh()->avatar_path;
    expect($url)->toContain('avatars/')->and(getimagesizefromstring(Storage::disk('public')->get($path)))->toMatchArray([0 => 256, 1 => 256, 'mime' => 'image/webp']);

    $this->actingAs($this->user)->post('/api/v1/me/avatar', ['photo' => UploadedFile::fake()->image('new.png', 300, 300)], $this->spa)->assertOk();
    Storage::disk('public')->assertMissing($path);   // the old one is gone
    $this->actingAs($this->user)->post('/api/v1/me/avatar', ['photo' => UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf')], $this->spa)->assertUnprocessable();
    $this->actingAs($this->user)->deleteJson('/api/v1/me/avatar', [], $this->spa)->assertOk()->assertJsonPath('data.avatar_url', null);
});

it('lists where you are signed in and signs other devices out, never showing session ids', function (): void {
    foreach (['s-phone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1', 's-pc' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36'] as $id => $agent) {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $this->user->id, 'ip_address' => '203.0.113.7', 'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->timestamp]);
    }
    DB::table('sessions')->insert(['id' => 's-someone-else', 'user_id' => User::factory()->create()->id, 'ip_address' => null, 'user_agent' => '', 'payload' => '', 'last_activity' => now()->timestamp]);
    $list = $this->actingAs($this->user)->getJson('/api/v1/me/sessions')->assertOk()->json('data');
    expect(array_column($list, 'device'))->toContain('Safari on iOS', 'Chrome on Windows')->and(json_encode($list))->not->toContain('s-phone');

    $phone = collect($list)->firstWhere('device', 'Safari on iOS')['id'];
    $this->actingAs($this->user)->deleteJson("/api/v1/me/sessions/{$phone}", [], $this->spa)->assertNoContent();
    expect(DB::table('sessions')->where('id', 's-phone')->exists())->toBeFalse()->and(DB::table('sessions')->where('id', 's-pc')->exists())->toBeTrue();
    $this->actingAs($this->user)->deleteJson('/api/v1/me/sessions/others', [], $this->spa)->assertNoContent();
    expect(DB::table('sessions')->where('id', 's-pc')->exists())->toBeFalse()->and(DB::table('sessions')->where('id', 's-someone-else')->exists())->toBeTrue();
    $this->actingAs($this->user)->getJson('/api/v1/me/passkeys')->assertOk()->assertJsonPath('data', []);
});
