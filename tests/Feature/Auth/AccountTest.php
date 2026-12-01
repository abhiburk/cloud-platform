<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/* Your own account: name, sign-in email (verified again when changed) and password (Fortify, from the SPA). */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
    $this->spa = ['Referer' => 'http://cloud-platform.test/', 'Accept' => 'application/json'];
    $this->user = User::factory()->create(['email' => 'abhishek@globex.in', 'password' => Hash::make('correct horse battery')])->fresh();
});

it('changes the name, and asks to verify a new email again', function (): void {
    Notification::fake();
    $this->actingAs($this->user)->putJson('/auth/user/profile-information', ['name' => 'Abhishek B', 'email' => 'abhishek@globex.in'], $this->spa)->assertOk();
    expect($this->user->fresh()->name)->toBe('Abhishek B')->and($this->user->fresh()->email_verified_at)->not->toBeNull();

    $this->actingAs($this->user)->putJson('/auth/user/profile-information', ['name' => 'Abhishek B', 'email' => 'ab@globex.in'], $this->spa)->assertOk();
    expect($this->user->fresh()->email)->toBe('ab@globex.in')->and($this->user->fresh()->email_verified_at)->toBeNull();
    Notification::assertSentTo($this->user->fresh(), VerifyEmail::class);

    User::factory()->create(['email' => 'taken@globex.in']);
    $this->actingAs($this->user)->putJson('/auth/user/profile-information', ['name' => 'Abhishek B', 'email' => 'taken@globex.in'], $this->spa)
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('changes the password only with the current one', function (): void {
    $this->actingAs($this->user)->putJson('/auth/user/password', ['current_password' => 'wrong one', 'password' => 'a brand new passphrase', 'password_confirmation' => 'a brand new passphrase'], $this->spa)
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->actingAs($this->user)->putJson('/auth/user/password', ['current_password' => 'correct horse battery', 'password' => 'a brand new passphrase', 'password_confirmation' => 'a brand new passphrase'], $this->spa)
        ->assertOk();
    expect(Hash::check('a brand new passphrase', $this->user->fresh()->password))->toBeTrue();
});
