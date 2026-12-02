<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;

/** An organization as one of its members sees it: their role and what it allows. */
final class OrganizationResource extends JsonResource
{
    public function __construct(Organization $organization, private readonly Member $member)
    {
        parent::__construct($organization);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Organization $organization */
        $organization = $this->resource;

        return [
            'id' => $organization->id,
            'object' => 'organization',
            'name' => $organization->name,
            'account_number' => $organization->account_number,
            // Set while the organization is being closed: when it closes (the owner can cancel until then).
            'closes_at' => $organization->isClosing() ? $organization->close_after?->toIso8601ZuluString() : null,
            'role' => $this->member->role->value,
            'permissions' => array_map(static fn (Permission $p): string => $p->value, $this->member->role->permissions()),
            'created_at' => $organization->created_at->toIso8601ZuluString(),
        ];
    }
}
