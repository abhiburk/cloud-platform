<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalAcceptance;
use Modules\Site\Domain\LegalDocument;

/* Branding and legal documents: what the portal shows before sign-in, and who accepted which version. */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
});

function publish(string $kind, string $version, array $overrides = []): LegalDocument
{
    return LegalDocument::query()->create([
        'kind' => $kind, 'title' => ucfirst(str_replace('_', ' ', $kind)), 'version' => $version, 'content' => "<p>{$kind} {$version}</p>",
        'effective_at' => now()->subMinute(), 'published_at' => now()->subMinute(), ...$overrides,
    ]);
}

function signUpBody(array $overrides = []): array
{
    return ['name' => 'Anna Schmidt', 'email' => 'anna@example.de', 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery',
        'country_code' => 'DE', 'mobile' => null, ...$overrides];
}

it('serves the operator\'s branding and shows changes at once', function (): void {
    $this->getJson('/api/v1/site')->assertOk()->assertJsonPath('data.brand.name', 'Jeev Cloud')->assertJsonPath('data.brand.default_country', 'IN')->assertJsonPath('data.brand.theme', 'workspace')->assertJsonPath('data.legal', []);

    Brand::current()->update(['headline' => 'Servers in Frankfurt, billed by the hour.', 'highlights' => ['EU data residency', 'VAT invoices'], 'footer_line' => 'Hosted in the EU', 'default_country' => 'DE']);
    $this->getJson('/api/v1/site')->assertJsonPath('data.brand.headline', 'Servers in Frankfurt, billed by the hour.')
        ->assertJsonPath('data.brand.highlights', ['EU data residency', 'VAT invoices'])->assertJsonPath('data.brand.footer_line', 'Hosted in the EU')->assertJsonPath('data.brand.default_country', 'DE');
});

it('publishes only documents in force, the newest version, with safe content', function (): void {
    publish('terms', '2026-01');
    publish('terms', '2026-12', ['content' => '<h2>Terms</h2><p onclick="steal()">Fair use</p><script>alert(1)</script>']);
    publish('privacy', '2027-01', ['effective_at' => now()->addMonth()]);                       // not yet in force
    LegalDocument::query()->create(['kind' => 'refund', 'title' => 'Refunds', 'version' => 'draft', 'content' => '<p>x</p>', 'effective_at' => now()]);   // draft
    publish('acceptable_use', '2026-12', ['content' => null, 'external_url' => 'https://legal.example.com/aup']);

    $legal = collect($this->getJson('/api/v1/site')->json('data.legal'));
    expect($legal->pluck('kind')->all())->toBe(['terms', 'acceptable_use'])
        ->and($legal->firstWhere('kind', 'terms')['version'])->toBe('2026-12');

    $terms = $this->getJson('/api/v1/legal/terms')->assertOk()->json('data');
    expect($terms['content_html'])->toContain('Fair use')->not->toContain('script')->not->toContain('onclick');
    $this->getJson('/api/v1/legal/acceptable-use')->assertJsonPath('data.external_url', 'https://legal.example.com/aup')->assertJsonPath('data.content_html', null);
    $this->getJson('/api/v1/legal/privacy')->assertNotFound();
    $this->getJson('/api/v1/legal/refund')->assertNotFound();
});

it('asks for the terms at sign-up only once they are published, and records which versions were accepted', function (): void {
    $this->postJson('/auth/register', signUpBody())->assertCreated();
    expect(User::query()->sole()->terms_version)->toBeNull();
    $this->postJson('/auth/logout')->assertNoContent();

    $terms = publish('terms', '2026-12');
    $privacy = publish('privacy', '2026-12');
    $this->postJson('/auth/register', signUpBody(['email' => 'max@example.de']))->assertUnprocessable()->assertJsonValidationErrors('terms');
    $this->postJson('/auth/register', signUpBody(['email' => 'max@example.de', 'terms' => true]))->assertCreated();

    $max = User::query()->where('email', 'max@example.de')->sole();
    expect($max->terms_version)->toBe('2026-12')
        ->and(LegalAcceptance::query()->where('user_id', $max->id)->pluck('legal_document_id')->sort()->values()->all())->toBe(collect([$terms->id, $privacy->id])->sort()->values()->all());
});

it('asks existing users to accept a new version that requires it, once', function (): void {
    publish('terms', '2026-12');
    $this->postJson('/auth/register', signUpBody(['terms' => true]))->assertCreated();
    $this->getJson('/api/v1/me')->assertJsonPath('data.pending_legal', []);

    $new = publish('terms', '2027-03', ['requires_acceptance' => true]);
    $this->getJson('/api/v1/me')->assertJsonPath('data.pending_legal.0.version', '2027-03');

    $this->postJson("/api/v1/legal/{$new->id}/accept")->assertOk()->assertJsonPath('data.pending', 0);
    $this->postJson("/api/v1/legal/{$new->id}/accept")->assertOk();                                  // idempotent
    $this->getJson('/api/v1/me')->assertJsonPath('data.pending_legal', []);
    expect(LegalAcceptance::query()->where('legal_document_id', $new->id)->count())->toBe(1);
});
