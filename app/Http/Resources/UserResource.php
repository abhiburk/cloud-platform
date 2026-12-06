<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Domain\CloudService;
use Modules\Organizations\Application\Impersonation;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Http\Resources\OrganizationResource;
use Modules\Site\Application\Legal;
use Modules\Site\Domain\LegalDocument;

/** @mixin User */
final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'user',
            'name' => $this->name,
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            'country_code' => $this->country_code,
            'mobile' => $this->mobile,
            /** The language of their emails (English unless they chose another one offered). */
            'locale' => $this->resource->locale ?? 'en',
            // Null: dates show in the browser's time zone.
            'timezone' => $this->timezone,
            'preferences' => (object) ($this->preferences ?? []),
            'avatar_url' => $this->avatar_path === null ? null : Storage::disk('public')->url($this->avatar_path),
            'two_factor_enabled' => $this->two_factor_confirmed_at !== null,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            // The organization the portal shows (with this user's role and permissions), and how many they belong to.
            'current_organization' => $this->currentOrganization(),
            'organization_count' => Member::query()->where('user_id', $this->id)->count(),
            /** Cloud services offered now (keys): the portal hides what isn't. */
            'offered_services' => CloudService::offeredKeys(),
            // Our staff signed in as this person (support): the portal shows a banner; legal acceptance waits for the person.
            'impersonated_by' => ($staffSession = app(Impersonation::class)->current($request)) === null ? null : ['name' => $staffSession['staff']],
            // New versions of legal documents this user must accept before going on.
            'pending_legal' => $staffSession !== null ? [] : array_map(static fn (LegalDocument $d): array => ['id' => $d->id, 'kind' => $d->kind->value, 'slug' => $d->kind->slug(), 'title' => $d->title, 'version' => $d->version],
                app(Legal::class)->pending($this->resource)),
        ];
    }

    private function currentOrganization(): ?OrganizationResource
    {
        $member = $this->current_organization_id === null ? null
            : Member::query()->with('organization')->where('user_id', $this->id)->where('organization_id', $this->current_organization_id)->first();

        return $member === null ? null : new OrganizationResource($member->organization, $member);
    }
}
