<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Organizations\Domain\Member;

/** @mixin Member */
final class MemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'organization_member',
            'role' => $this->role->value,
            'user' => ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email],
            'two_factor_enabled' => $this->user->two_factor_confirmed_at !== null,
            'joined_at' => $this->created_at->toIso8601ZuluString(),
            // A member (role "member") works in every project, or only in these; other roles always in all.
            'all_projects' => $this->projectIds() === null,
            'project_ids' => $this->projectIds() ?? [],
        ];
    }
}
