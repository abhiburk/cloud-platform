<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Compute\Application\SshKeys;
use Modules\Compute\Domain\SshKey;
use Modules\Compute\Http\Requests\SshKeyRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The organization's SSH keys. Removing one never touches machines already running with it. */
final readonly class SshKeyController
{
    public function __construct(private SshKeys $keys) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => array_values(SshKey::query()->where('organization_id', $organization->id)->orderBy('name')->get()->map(self::json(...))->all())]);
    }

    public function store(SshKeyRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $key = $this->keys->add($organization->id, $user instanceof User ? $user : throw new \LogicException, $request->string('name')->toString(), $request->string('public_key')->toString());

        return new JsonResponse(['data' => self::json($key)], 201);
    }

    public function destroy(Request $request, Organization $organization, string $sshKey): Response
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        (SshKey::query()->where('organization_id', $organization->id)->whereKey($sshKey)->first() ?? throw new NotFoundHttpException)->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function json(SshKey $key): array
    {
        [$type] = explode(' ', $key->public_key, 2);

        return ['object' => 'ssh_key', 'id' => $key->id, 'name' => $key->name, 'type' => $type, 'fingerprint' => $key->fingerprint, 'created_at' => $key->created_at->toIso8601ZuluString()];
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
