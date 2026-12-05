<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalDocument;

/** What the portal shows before anyone signs in: branding, theme and the legal documents in force. Cached. */
final class SiteInfo
{
    public const string CACHE_KEY = 'site.info.v1';

    /** @return array<string, mixed> */
    public function get(): array
    {
        /** @var array<string, mixed> */
        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            $brand = Brand::current();
            $url = static fn (?string $path): ?string => $path === null ? null : Storage::disk('public')->url($path);

            return [
                'object' => 'site',
                'brand' => [
                    'name' => $brand->name, 'theme' => $brand->theme, 'default_country' => $brand->default_country, 'logo_url' => $url($brand->logo_path), 'logo_dark_url' => $url($brand->logo_dark_path),
                    'website_url' => $brand->website_url, 'status_page_url' => $brand->status_page_url, 'favicon_url' => $url($brand->favicon_path),
                    'headline' => $brand->headline, 'pitch' => $brand->pitch, 'highlights' => $brand->highlights, 'footer_line' => $brand->footer_line,
                    'support_email' => $brand->support_email, 'support_phone' => $brand->support_phone,
                    'company_legal_name' => $brand->company_legal_name, 'company_address' => $brand->company_address,
                ],
                'captcha' => app(Captcha::class)->public(),
                /** Languages customers can choose for their emails (Settings → Languages), English first. */
                'languages' => array_map(static fn (string $code, string $name): array => ['code' => $code, 'name' => $name], array_keys($offered = app(Languages::class)->offered()), $offered),   // Settings → Captcha: what the sign-in screens show (no secret)
                'legal' => array_values(array_map(static fn (LegalDocument $d): array => [
                    'kind' => $d->kind->value, 'slug' => $d->kind->slug(), 'title' => $d->title, 'version' => $d->version,
                    'effective_at' => $d->effective_at->toIso8601ZuluString(), 'external_url' => $d->external_url, 'accepted_at_sign_up' => $d->kind->acceptedAtSignUp(),
                ], LegalDocument::allCurrent())),
            ];
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
