<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\SshKey;

/** An organization's SSH public keys: checked, fingerprinted (OpenSSH's SHA256 form) and never duplicated. */
final class SshKeys
{
    private const array TYPES = ['ssh-ed25519', 'ssh-rsa', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521', 'sk-ssh-ed25519@openssh.com', 'sk-ecdsa-sha2-nistp256@openssh.com'];

    /** @param  string|null  $projectId  one project's key, or (null) every project's */
    public function add(string $organizationId, User $user, string $name, string $publicKey, ?string $projectId = null): SshKey
    {
        [$normalized, $fingerprint] = self::parse($publicKey);
        $duplicate = ValidationException::withMessages(['public_key' => 'This key is already added to the organization.']);
        if (SshKey::query()->where('organization_id', $organizationId)->where('fingerprint', $fingerprint)->exists()) {
            throw $duplicate;
        }
        try {
            // Own savepoint: a key added at the same moment fails alone, without breaking the surrounding transaction.
            return DB::transaction(fn (): SshKey => SshKey::query()->create(['organization_id' => $organizationId, 'name' => trim($name), 'public_key' => $normalized,
                'fingerprint' => $fingerprint, 'created_by' => $user->id, 'project_id' => $projectId]));
        } catch (UniqueConstraintViolationException) {
            throw $duplicate;
        }
    }

    /**
     * "type base64 [comment]" → the key as stored (type, data, comment) and its fingerprint, or a validation error.
     *
     * @return array{0: string, 1: string}
     */
    public static function parse(string $publicKey): array
    {
        $parts = preg_split('/\s+/', trim($publicKey), 3) ?: [];
        $type = $parts[0] ?? '';
        $blob = base64_decode($parts[1] ?? '', true);
        // The key data starts with its own type (a length-prefixed string), so a pasted private key or garbage fails here.
        $prefix = is_string($blob) && strlen($blob) > 4 ? substr($blob, 4, unpack('N', substr($blob, 0, 4))[1] ?? 0) : null;
        if (! in_array($type, self::TYPES, true) || $prefix !== $type || ($type === 'ssh-rsa' && strlen((string) $blob) < 270)) {
            throw ValidationException::withMessages(['public_key' => 'That is not an SSH public key. Paste the contents of your .pub file (it starts with ssh-ed25519, ssh-rsa or ecdsa-sha2-…). RSA keys need at least 2048 bits.']);
        }
        $comment = isset($parts[2]) ? mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $parts[2]) ?? '', 0, 100) : '';

        return [trim("{$type} {$parts[1]} {$comment}"), 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) $blob, true)), '=')];
    }
}
